<?php

namespace App\Shop;

use App\Customers\CustomerDirectory;
use App\Customers\WelcomeHousehold;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Newsletter\CheckoutSignup;
use App\Stats\DailyCounter;
use App\Stripe\StripeCheckout;
use App\Stripe\StripeClient;
use App\Stripe\StripeException;
use App\Support\LocalizedUrl;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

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

    /**
     * Os mesmos dois tetos para a /48 inteira em IPv6 (ClientIp::wideKey):
     * uma /48 sao 65 536 /64, e cada /64 tinha os seus cinco (revisao de
     * seguranca de 2026-12-10). Quatro vezes os da /64: um escritorio ou um
     * predio atras da mesma /48 nao os sente.
     */
    public const MAX_UNPAID_PER_WIDE = 20;

    public const MAX_OPEN_AND_UNPAID_PER_WIDE = 40;

    public function __construct(
        private CartQuoter $quoter,
        private StripeCheckout $stripeCheckout,
        private StripeClient $stripe,
        private CustomerDirectory $customers,
        private MultibancoPolicy $multibanco,
        private WelcomeHousehold $welcome,
        private HandDelivery $handDelivery,
        private CheckoutSignup $signup,
    ) {}

    /**
     * O endereco para onde mandar o cliente: a pagina do Stripe, ou a
     * pagina da compra anterior deste carrinho se essa ja foi paga.
     *
     * @param  array{name: string, email: string, phone: string, nif: string|null}  $customer
     * @param  array{line1: string, line2: string|null, postal_code: string, city: string}  $address
     * @param  array<string, mixed>|null  $campaignOrigin  De onde chegou o visitante (CampaignOrigin::fromSession()).
     * @param  array<string, mixed>|null  $metaSignals  Para a Conversions API, so com consentimento (MetaPixel::signals()).
     *
     * @throws ValidationException quando o carrinho nao deixa pagar, o codigo nao vale ou o total mudou
     * @throws StripeException
     */
    public function start(Cart $cart, array $customer, array $address, string $locale, int $expectedTotalCents, ?User $account = null, ?string $ip = null, ?string $wideIp = null, ?int $expectedGiftVariantId = null, ?array $campaignOrigin = null, ?array $metaSignals = null, string $delivery = Order::DELIVERY_POST, ?string $contactPreference = null, ?bool $newsletter = null): string
    {
        // Dois cliques (ou duas abas) ao mesmo tempo liam a mesma sessao
        // anterior e abriam duas novas, ambas pagaveis. Um de cada vez.
        $lock = Cache::lock("shop-checkout:{$cart->id}", StripeCheckout::LOCK_SECONDS);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.busy')]);
        }

        try {
            return $this->startLocked($cart, $customer, $address, $locale, $expectedTotalCents, $account, self::ipHash($ip), self::ipHash($wideIp), $expectedGiftVariantId, $campaignOrigin, $metaSignals, $delivery, $contactPreference, $newsletter);
        } finally {
            $lock->release();
        }
    }

    /**
     * O IP nao se guarda: so um HMAC dele com a APP_KEY, para comparar.
     */
    public static function ipHash(?string $ip): ?string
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
     *
     * O mesmo para a /48 em IPv6, com os tetos MAX_*_PER_WIDE (revisao de
     * seguranca de 2026-12-10). E entre o teto curto e o largo so abrem
     * sessoes sem o Multibanco (MultibancoPolicy): o teto de cinco por pagar
     * e mesmo cinco, e nao nove.
     */
    private function ensureFewUnpaid(?string $ipHash, ?string $wideHash, Cart $cart): void
    {
        $levels = [
            ['ip_hash', $ipHash, self::MAX_UNPAID_PER_IP, self::MAX_OPEN_AND_UNPAID_PER_IP],
            ['ip_wide_hash', $wideHash, self::MAX_UNPAID_PER_WIDE, self::MAX_OPEN_AND_UNPAID_PER_WIDE],
        ];

        foreach ($levels as [$column, $hash, $maxUnpaid, $maxOpenAndUnpaid]) {
            if ($hash === null) {
                continue;
            }

            $unpaid = $this->multibanco->unpaid($column, $hash);
            $open = $this->multibanco->open($column, $hash, $cart->id);

            if ($unpaid >= $maxUnpaid || $unpaid + $open >= $maxOpenAndUnpaid) {
                throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.pending_limit')]);
            }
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
     * So a contagem e a compra que reserva o uso ficam debaixo do cadeado,
     * nunca os pedidos ao Stripe (revisao de seguranca de 2026-12-10): com
     * eles la dentro, um "Pagar" repetido de quem quisesse prendia um codigo
     * publico aos outros, segundos de cada vez.
     *
     * @param  callable(): Checkout  $reserve
     */
    private function withPromoLock(Cart $cart, callable $reserve): Checkout
    {
        if ($cart->promo_code === null || trim($cart->promo_code) === '') {
            return $reserve();
        }

        $code = PromoCode::normalizeCode($cart->promo_code);
        $promoCode = PromoCode::query()->where('code', $code)->first();

        if ($promoCode === null || ! $promoCode->isLimited()) {
            return $reserve();
        }

        $lock = Cache::lock('shop-promo:'.$code, StripeCheckout::LOCK_SECONDS);

        try {
            $lock->block(self::PROMO_LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.busy')]);
        }

        try {
            return $reserve();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array{name: string, email: string, phone: string, nif: string|null}  $customer
     * @param  array{line1: string, line2: string|null, postal_code: string, city: string}  $address
     * @param  array<string, mixed>|null  $campaignOrigin
     * @param  array<string, mixed>|null  $metaSignals
     */
    private function startLocked(Cart $cart, array $customer, array $address, string $locale, int $expectedTotalCents, ?User $account, ?string $ipHash = null, ?string $wideHash = null, ?int $expectedGiftVariantId = null, ?array $campaignOrigin = null, ?array $metaSignals = null, string $delivery = Order::DELIVERY_POST, ?string $contactPreference = null, ?bool $newsletter = null): string
    {
        // Ja pago vem primeiro: quem pagou (ou gerou a referencia) e voltou
        // atras vai ver essa compra, mesmo que um preco tenha mudado entretanto.
        [$previous, $paid] = $this->previous($cart);

        if ($paid !== null) {
            return url(LocalizedUrl::path("/compra/{$paid->token}", $locale));
        }

        $checkout = $this->withPromoLock($cart, fn (): Checkout => $this->reserve($cart, $customer, $address, $locale, $expectedTotalCents, $account, $ipHash, $wideHash, $expectedGiftVariantId, $campaignOrigin, $metaSignals, $delivery, $contactPreference, $newsletter));

        // A compra nova ja existe (e segura o codigo): se a anterior nao se
        // deixar expirar, ou afinal foi paga, a nova nao chega a abrir.
        try {
            $paid = $this->expire($previous);
        } catch (Throwable $exception) {
            $checkout->update(['status' => 'expired']);

            throw $exception;
        }

        if ($paid !== null) {
            $checkout->update(['status' => 'expired']);

            return url(LocalizedUrl::path("/compra/{$paid->token}", $locale));
        }

        // Quem paga com a sessao aberta fica com a lingua em que paga.
        if ($account !== null) {
            $this->customers->rememberLocale($account, $locale);
        }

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
     * As contas, as regras e a compra congelada, sem pedidos ao Stripe: e o
     * que corre debaixo do cadeado do codigo. A compra nasce ja com o prazo
     * da sessao, que e o que a faz contar como um uso do codigo.
     *
     * @param  array{name: string, email: string, phone: string, nif: string|null}  $customer
     * @param  array{line1: string, line2: string|null, postal_code: string, city: string}  $address
     * @param  array<string, mixed>|null  $campaignOrigin
     * @param  array<string, mixed>|null  $metaSignals
     */
    private function reserve(Cart $cart, array $customer, array $address, string $locale, int $expectedTotalCents, ?User $account, ?string $ipHash, ?string $wideHash, ?int $expectedGiftVariantId, ?array $campaignOrigin = null, ?array $metaSignals = null, string $delivery = Order::DELIVERY_POST, ?string $contactPreference = null, ?bool $newsletter = null): Checkout
    {
        // A entrega em mao so vale com a opcao ligada e a morada nos codigos
        // do dono: a pagina pode ser de antes de ele a desligar.
        if ($delivery === Order::DELIVERY_HAND
            && (! $this->handDelivery->available() || ! $this->handDelivery->covers($address['postal_code']))) {
            throw ValidationException::withMessages(['delivery' => trans('store.checkout.errors.hand_delivery')]);
        }

        $quote = $this->quoter->quote($cart, $customer['email'], $delivery);

        // Com este email o carrinho cai num escalao de brinde que pede uma
        // escolha (um codigo pessoal baixou a base): diz-se isso, nao um
        // "o carrinho mudou" generico.
        if ($quote->gift !== null && $quote->gift->needsChoice) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.gift_choice')]);
        }

        // Sem os portes, um codigo pode deixar o total abaixo do minimo do
        // Stripe, que pelo correio ainda se cobrava: diz-se na forma de
        // entrega, onde o correio esta a um clique.
        if ($delivery === Order::DELIVERY_HAND && $quote->belowMinimum) {
            throw ValidationException::withMessages(['delivery' => trans('store.cart.below_minimum')]);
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

        // Um codigo de boas-vindas por casa (WelcomeHousehold): um dominio
        // catch-all dava um codigo por cada endereco inventado (revisao de
        // seguranca de 2026-12-10).
        if ($quote->promoStatus === 'applied' && $quote->promoCodeId !== null
            && PromoCode::query()->whereKey($quote->promoCodeId)->value('channel') === PromoCode::CHANNEL_WELCOME
            && $this->welcome->alreadyUsed($address, $customer['phone'], $cart->id)) {
            throw ValidationException::withMessages(['promo_code' => trans('store.checkout.errors.welcome_used')]);
        }

        $this->ensureFewUnpaid($ipHash, $wideHash, $cart);

        $lines = array_map(fn (QuoteLine $line): array => [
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
        ], $quote->lines);

        // So o primeiro checkout do carrinho conta no funil (pagar outra vez
        // nao e outra pessoa a comecar).
        $firstOfCart = ! Checkout::query()->where('cart_id', $cart->id)->exists();

        // A caixa do passo 1 (CheckoutSignup): marcada para o email da compra,
        // inscreve depois de pagar e poe-no na base de clientes (`false`). Por
        // marcar fica `null`: nao escolheu e nao entra. `true` (a recusa do
        // antigo passo 3) ja nao nasce. O estado da caixa que o "Pagar" traz
        // so estreita: um desmarcar que nao chegou a gravar (um 429, um 5xx,
        // a rede) ganha ao tique gravado; marcada, sem o tique gravado, nada.
        $optedIn = $this->signup->optedIn($cart, $customer['email']) && $newsletter !== false;

        $checkout = Checkout::query()->create([
            'user_id' => $account?->id,
            'newsletter_opt_in' => $optedIn ? true : null,
            'marketing_opt_out' => $optedIn ? false : null,
            'token' => Str::random(64),
            'cart_id' => $cart->id,
            'items_snapshot' => $lines,
            'delivery_method' => $delivery,
            'customer' => $delivery === Order::DELIVERY_HAND ? [...$customer, 'contact_preference' => $contactPreference] : $customer,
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
            'expires_at' => StripeCheckout::sessionExpiry($quote->promoCodeId),
            'ip_hash' => $ipHash,
            'ip_wide_hash' => $wideHash,
            // Se a sessao oferece o Multibanco (MultibancoPolicy): decidido
            // aqui, com as contas de agora, e gravado para os tetos contarem
            // so as sessoes que podem vir a ser encomendas por pagar.
            'multibanco' => $this->multibanco->refusal($lines, $ipHash, $wideHash, $cart->id) === null,
            // O clique num email que o carrinho trazia, tal e qual: a janela
            // conta-se do pagamento, que pode vir dias depois (o Multibanco),
            // e e o App\Marketing\Attribution que a ve.
            'attribution' => $cart->attribution,
            // De onde chegou quem paga (UTMs da sessao): passa para a encomenda
            // quando ela nascer (App\Marketing\CampaignOrigin).
            'campaign_origin' => $campaignOrigin,
            // Os cookies do Pixel e o user agent, so com a categoria
            // `marketing` aceite: o aviso do Stripe manda a compra a Meta.
            'meta_signals' => $metaSignals,
        ]);

        if ($firstOfCart) {
            DailyCounter::bumpFunnel(DailyCounter::CHECKOUT);
        }

        return $checkout;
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
