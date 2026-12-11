<?php

namespace App\Shop;

use App\Customers\CustomerDirectory;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Stripe\StripeCheckout;
use App\Stripe\StripeClient;
use App\Stripe\StripeException;
use App\Support\LocalizedUrl;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * O "Pagar" da loja: volta a fazer as contas do carrinho, congela a compra
 * num `checkout` (o retrato) e abre a sessao do Stripe a partir dele. Nao
 * cria encomenda — essa nasce no webhook, do retrato.
 *
 * Cobra-se o total que o cliente viu e nenhum outro: se as contas de agora
 * nao dao esse total (um preco mudou, o stock acabou, o codigo ja nao vale),
 * nada se cria e o cliente volta a pagina para ver o novo.
 */
class CheckoutService
{
    /**
     * Quanto espera quem paga com um codigo que outro carrinho esta a usar.
     */
    public const PROMO_LOCK_WAIT_SECONDS = 5;

    /**
     * Encomendas da loja por pagar (referencias Multibanco) por IP: cada uma
     * prende o stock ate expirar, e um so IP esgotava a loja sem pagar nada
     * (segunda ronda da revisao de seguranca de 2026-11-27). So pelo IP:
     * pelo email, qualquer um bloqueava a compra de outra pessoa com
     * Multibancos no email dela. Cinco, por causa dos IPs partilhados das
     * operadoras moveis.
     */
    public const MAX_UNPAID_PER_IP = 5;

    /**
     * Encomendas por pagar mais sessoes do Stripe ainda abertas noutros
     * carrinhos, por IP. Mais largo que o de cima: cinco pessoas atras do
     * mesmo IP de uma operadora movel que abrem "Pagar" e desistem nao podem
     * fechar a loja a quem vem a seguir (revisao do pen testing de
     * 2026-12-09).
     */
    public const MAX_OPEN_AND_UNPAID_PER_IP = 10;

    public function __construct(
        private CartQuoter $quoter,
        private StripeCheckout $stripeCheckout,
        private StripeClient $stripe,
        private CustomerDirectory $customers,
    ) {}

    /**
     * O endereco para onde mandar o cliente: a pagina do Stripe, ou a
     * pagina da compra anterior deste carrinho se essa ja foi paga.
     *
     * @param  array{name: string, email: string, phone: string, nif: string|null}  $customer
     * @param  array{line1: string, line2: string|null, postal_code: string, city: string}  $address
     *
     * @throws ValidationException quando o carrinho nao deixa pagar, o codigo nao vale ou o total mudou
     * @throws StripeException
     */
    public function start(Cart $cart, array $customer, array $address, string $locale, int $expectedTotalCents, ?User $account = null, ?bool $marketingOptOut = null, ?string $ip = null, ?int $expectedGiftVariantId = null): string
    {
        // Dois cliques (ou duas abas) ao mesmo tempo liam a mesma sessao
        // anterior e abriam duas novas, ambas pagaveis. Um de cada vez.
        $lock = Cache::lock("shop-checkout:{$cart->id}", StripeCheckout::LOCK_SECONDS);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.busy')]);
        }

        try {
            return $this->withPromoLock($cart, fn (): string => $this->startLocked($cart, $customer, $address, $locale, $expectedTotalCents, $account, $marketingOptOut, $this->ipHash($ip), $expectedGiftVariantId));
        } finally {
            $lock->release();
        }
    }

    /**
     * O IP nao se guarda: so um HMAC dele com a APP_KEY, para comparar.
     */
    private function ipHash(?string $ip): ?string
    {
        return $ip === null || $ip === '' ? null : hash_hmac('sha256', $ip, (string) config('app.key'));
    }

    /**
     * Recusa uma compra nova a um IP que ja tem MAX_UNPAID_PER_IP encomendas
     * da loja por pagar, ou MAX_OPEN_AND_UNPAID_PER_IP contando tambem as
     * sessoes do Stripe ainda abertas noutros carrinhos: a encomenda so nasce quando o cliente escolhe o
     * Multibanco na pagina do Stripe, e abrir dezenas de sessoes em carrinhos
     * diferentes e so depois escolher o Multibanco em todas passava ao lado
     * do limite (pen testing de 2026-12-09). A sessao deste carrinho nao
     * conta: e substituida pela nova.
     */
    private function ensureFewUnpaid(?string $ipHash, Cart $cart): void
    {
        if ($ipHash === null) {
            return;
        }

        $unpaid = Order::query()
            ->where('orders.status', 'pending_payment')
            ->where('orders.payment_status', 'pending')
            ->join('checkouts', 'checkouts.order_id', '=', 'orders.id')
            ->where('checkouts.ip_hash', $ipHash)
            ->count();

        $open = Checkout::query()
            ->where('ip_hash', $ipHash)
            ->where('status', 'open')
            ->whereNull('order_id')
            ->where(fn ($query) => $query->whereNull('cart_id')->orWhere('cart_id', '!=', $cart->id))
            ->where('expires_at', '>', now())
            ->count();

        if ($unpaid >= self::MAX_UNPAID_PER_IP || $unpaid + $open >= self::MAX_OPEN_AND_UNPAID_PER_IP) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.pending_limit')]);
        }
    }

    /**
     * Os usos de um codigo contam-se pelas compras abertas e encomendas por
     * pagar (PromoCodeValidator): le-se e depois cria-se a compra. Dois
     * carrinhos com o mesmo codigo a pagar ao mesmo tempo liam ambos "ha
     * lugar"; com o cadeado do codigo, um de cada vez. So nos codigos com
     * limite (usos, um por email, pessoal): num codigo de campanha sem limite
     * nao ha nada a contar, e dois clientes pagam ao mesmo tempo. Quem chega
     * em segundo espera um pouco antes de ouvir "espera um momento".
     *
     * @param  callable(): string  $start
     */
    private function withPromoLock(Cart $cart, callable $start): string
    {
        if ($cart->promo_code === null || trim($cart->promo_code) === '') {
            return $start();
        }

        $code = PromoCode::normalizeCode($cart->promo_code);
        $promoCode = PromoCode::query()->where('code', $code)->first();

        if ($promoCode === null || ! $promoCode->isLimited()) {
            return $start();
        }

        $lock = Cache::lock('shop-promo:'.$code, StripeCheckout::LOCK_SECONDS);

        try {
            $lock->block(self::PROMO_LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.busy')]);
        }

        try {
            return $start();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array{name: string, email: string, phone: string, nif: string|null}  $customer
     * @param  array{line1: string, line2: string|null, postal_code: string, city: string}  $address
     */
    private function startLocked(Cart $cart, array $customer, array $address, string $locale, int $expectedTotalCents, ?User $account, ?bool $marketingOptOut, ?string $ipHash = null, ?int $expectedGiftVariantId = null): string
    {
        // Ja pago vem primeiro: quem pagou (ou gerou a referencia) e voltou
        // atras vai ver essa compra, mesmo que um preco tenha mudado entretanto.
        [$previous, $paid] = $this->previous($cart);

        if ($paid !== null) {
            return url(LocalizedUrl::path("/compra/{$paid->token}", $locale));
        }

        $quote = $this->quoter->quote($cart, $customer['email']);

        // Com este email o carrinho cai num escalao de brinde que pede uma
        // escolha (um codigo pessoal baixou a base): diz-se isso, nao um
        // "o carrinho mudou" generico.
        if ($quote->gift !== null && $quote->gift->needsChoice) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.gift_choice')]);
        }

        if (! $quote->canCheckout()) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.cart')]);
        }

        // Um codigo que nao fica aplicado com este email nao se cobra sem
        // ele as escondidas: o cliente corrige o email ou retira o codigo.
        if ($quote->promoStatus !== null && $quote->promoStatus !== 'applied') {
            throw ValidationException::withMessages(['promo_code' => (string) $quote->promoMessage]);
        }

        if ($quote->totalCents !== $expectedTotalCents) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.total_changed')]);
        }

        // O brinde nao muda o total: o que o cliente viu confere-se a parte
        // (0 = nenhum). Sem o campo (um pedido antigo), nao se confere.
        if ($expectedGiftVariantId !== null && ($quote->gift?->line?->variant->id ?? 0) !== $expectedGiftVariantId) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.gift_changed')]);
        }

        $this->ensureFewUnpaid($ipHash, $cart);

        $paid = $this->expire($previous);

        if ($paid !== null) {
            return url(LocalizedUrl::path("/compra/{$paid->token}", $locale));
        }

        // Quem paga com a sessao aberta fica com a lingua em que paga.
        if ($account !== null) {
            $this->customers->rememberLocale($account, $locale);
        }

        $checkout = Checkout::query()->create([
            'user_id' => $account?->id,
            'marketing_opt_out' => $marketingOptOut,
            'token' => Str::random(64),
            'cart_id' => $cart->id,
            'items_snapshot' => array_map(fn (QuoteLine $line): array => [
                'variant_id' => $line->variant->id,
                'product_name' => $line->productName,
                'variant_label' => $line->variantLabel,
                'sku' => $line->sku,
                'qty' => $line->qty,
                'unit_price_cents' => $line->unitCents,
                'personalization_surcharge_cents' => $line->surchargeCents,
                'line_total_cents' => $line->lineCents,
                'vat_rate' => $line->vatRate,
                'personalization' => $line->personalization,
                'fulfillment_mode' => $line->mode,
                'image_url' => $line->imageUrl,
                // O brinde de uma campanha: a 0 €, fica fora das linhas do Stripe.
                'gift_campaign_id' => $line->giftCampaignId,
            ], $quote->lines),
            'customer' => $customer,
            'shipping_address' => [
                'name' => $customer['name'],
                'line1' => $address['line1'],
                'line2' => $address['line2'],
                'postalCode' => $address['postal_code'],
                'city' => $address['city'],
                'country' => 'PT',
                'phone' => $customer['phone'],
            ],
            'subtotal_cents' => $quote->subtotalCents,
            'shipping_cents' => $quote->shippingCents,
            'discount_cents' => $quote->discountCents,
            'promo_code_id' => $quote->promoCodeId,
            'promo_code' => $quote->promoStatus === 'applied' ? $quote->promoCode : null,
            'total_cents' => $quote->totalCents,
            'locale' => $locale,
            'status' => 'open',
            'ip_hash' => $ipHash,
            // O clique num email que o carrinho trazia, tal e qual: a janela
            // conta-se do pagamento, que pode vir dias depois (o Multibanco),
            // e e o App\Marketing\Attribution que a ve.
            'attribution' => $cart->attribution,
        ]);

        try {
            return $this->stripeCheckout->startForCheckout(
                $checkout,
                url(LocalizedUrl::path("/compra/{$checkout->token}", $locale)),
                url(LocalizedUrl::path('/finalizar', $locale)),
            );
        } catch (StripeException $exception) {
            $checkout->update(['status' => 'expired']);

            // O que o Stripe diz sobe para o report(), mas sem os dados do
            // cliente: o Stripe pode repetir o email que recebeu.
            throw $exception->withoutPersonalData([
                $customer['email'], $customer['phone'], $customer['name'], $customer['nif'],
                $address['line1'], $address['line2'], $address['city'], $address['postal_code'],
            ]);
        }
    }

    /**
     * As compras ainda abertas deste carrinho, e a que o Stripe ja deu por
     * completa (pago, ou referencia Multibanco gerada), se houver uma.
     *
     * Uma sessao que o Stripe nao conhece (404) so se da por perdida com
     * provas de que ja nao se pode pagar: e de outro modo que nao o da chave
     * em uso (as chaves de teste trocadas pelas de producao), ou o prazo dela
     * ja passou. Ai essa compra passa a expirada e abre-se outra. Sem provas,
     * e qualquer outra falha a ler, sobe — sem saber se a anterior ainda se
     * pode pagar, nao se abre uma segunda.
     *
     * @return array{0: array<int, array{checkout: Checkout, status: string|null}>, 1: Checkout|null}
     */
    private function previous(Cart $cart): array
    {
        $open = [];

        foreach (Checkout::query()->where('cart_id', $cart->id)->where('status', 'open')->get() as $checkout) {
            $status = null;

            if ($checkout->stripe_session_id !== null) {
                try {
                    $status = $this->stripe->get("checkout/sessions/{$checkout->stripe_session_id}")['status'] ?? null;
                } catch (StripeException $exception) {
                    $gone = $exception->status === 404 && (
                        $this->stripe->isOtherMode($checkout->stripe_session_id)
                        || $checkout->expires_at?->isPast() === true
                    );

                    // Sobe para o controlador, que a reporta e mostra o erro
                    // generico ao cliente.
                    if (! $gone) {
                        throw $exception;
                    }

                    report($exception);
                    $checkout->update(['status' => 'expired']);

                    continue;
                }
            }

            if ($status === 'complete') {
                return [[], $checkout];
            }

            $open[] = ['checkout' => $checkout, 'status' => is_string($status) ? $status : null];
        }

        return [$open, null];
    }

    /**
     * Uma so sessao viva por carrinho: as compras anteriores ainda abertas
     * passam a expiradas, e as sessoes delas tambem. Se uma foi paga entre a
     * leitura e o expire, e devolvida em vez de se abrir outra.
     *
     * @param  array<int, array{checkout: Checkout, status: string|null}>  $previous
     */
    private function expire(array $previous): ?Checkout
    {
        foreach ($previous as ['checkout' => $checkout, 'status' => $status]) {
            if ($status === 'open') {
                try {
                    $this->stripe->post("checkout/sessions/{$checkout->stripe_session_id}/expire");
                } catch (StripeException $exception) {
                    $now = $this->stripe->get("checkout/sessions/{$checkout->stripe_session_id}")['status'] ?? null;

                    // Continua aberta (o expire falhou por outra razao): abrir
                    // outra deixava duas por pagar. Sobe para o controlador,
                    // que a reporta e mostra o erro generico; esta fica aberta.
                    if ($now === 'open') {
                        throw $exception;
                    }

                    // Ja nao estava aberta: expirou sozinha entretanto (nao
                    // impede a nova) ou o cliente acabou de a pagar.
                    report($exception);

                    if ($now === 'complete') {
                        return $checkout;
                    }
                }
            }

            $checkout->update(['status' => 'expired']);
        }

        return null;
    }
}
