<?php

namespace App\Stripe;

use App\Models\Checkout;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\ShippingSwitchOffer;
use App\Stripe\StripeCatalog as Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A Checkout Session do Stripe para pagar uma encomenda do backoffice.
 *
 * Cobra-se SEMPRE o que a encomenda diz, nao o catalogo: uma linha com o
 * preco normal da variante usa o Price dela (os relatorios do Stripe mostram
 * a variante), uma linha com o preco mudado leva um preco so dela, ligado ao
 * mesmo Product. Os portes vao como portes e o ajuste como linha (extra) ou
 * cupao de uso unico (desconto). Antes de pedir, confere-se que tudo soma o
 * total da encomenda — se nao somar, nao se cobra.
 *
 * A sessao faz-se a partir de um Charge, a descricao do que se cobra; a
 * encomenda e uma das maneiras de o escrever (Charge::fromOrder); a compra da
 * loja e a outra (Charge::fromCheckout, startForCheckout).
 *
 * Uma so sessao viva por encomenda: antes de criar outra, expira-se a
 * anterior. Assim um cliente com o link aberto em duas abas nao paga duas
 * vezes.
 */
class StripeCheckout
{
    /** Ja ha um pagamento a caminho (uma referencia Multibanco por pagar). */
    public const PROCESSING = 'processing';

    /**
     * Mais do que o pior caso de um pedido: tres leituras de 15 s com pausas, e
     * depois expirar, cupao e sessao.
     */
    public const LOCK_SECONDS = 120;

    /**
     * O minimo que o Stripe aceita no expires_at de uma sessao e 30 minutos
     * a contar de quando ELE a cria; o prazo calcula-se aqui antes do pedido
     * ir pela rede, e 30 certos chegavam la com um segundo a menos (o
     * Stripe recusava e o cliente nao conseguia pagar). Um minuto de folga.
     */
    public const SHORTEST_SESSION_MINUTES = 31;

    /** O minimo que o Stripe cobra em euros. */
    private const MINIMUM_CENTS = 50;

    public function __construct(
        private StripeClient $stripe,
        private Catalog $catalog,
    ) {}

    /**
     * Quando a encomenda se pode pagar pelo link.
     */
    public static function payable(Order $order): bool
    {
        return $order->payment_status === 'pending'
            && ! in_array($order->status, ['cancelled', 'refunded'], true);
    }

    /**
     * O tranco de quem abre uma sessao para esta encomenda. E o mesmo no /pagar
     * e no link gerado no backoffice.
     */
    public static function lockKey(Order $order): string
    {
        return "stripe-checkout:{$order->getKey()}";
    }

    /**
     * O endereco para onde mandar o cliente, ou PROCESSING quando a sessao
     * anterior ja foi submetida e o pagamento esta a caminho.
     */
    public function start(Order $order, string $returnUrl): string
    {
        // Dois cliques (ou duas abas) ao mesmo tempo liam a mesma sessao
        // anterior e criavam duas novas, ambas pagaveis. Um de cada vez.
        $lock = Cache::lock(self::lockKey($order), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new StripeException('Já está a ser aberto um pagamento para esta encomenda.');
        }

        try {
            return $this->startLocked($order->refresh(), $returnUrl);
        } finally {
            $lock->release();
        }
    }

    private function startLocked(Order $order, string $returnUrl): string
    {
        if (! self::payable($order)) {
            throw new StripeException('Esta encomenda já não está por pagar.');
        }

        if ($order->stripe_session_id !== null) {
            $previous = $this->stripe->get("checkout/sessions/{$order->stripe_session_id}");

            if (($previous['status'] ?? null) === 'complete') {
                return self::PROCESSING;
            }

            if (($previous['status'] ?? null) === 'open') {
                $this->stripe->post("checkout/sessions/{$order->stripe_session_id}/expire");
            }
        }

        $session = $this->stripe->post('checkout/sessions', $this->payload($order, $returnUrl));

        $order->forceFill(['stripe_session_id' => (string) $session['id']])->save();

        return (string) $session['url'];
    }

    /**
     * O tranco de quem abre uma sessao para os portes de uma proposta.
     */
    public static function shippingSwitchLockKey(ShippingSwitchOffer $offer): string
    {
        return "stripe-checkout:portes-{$offer->getKey()}";
    }

    /**
     * Quando os portes de uma proposta se podem pagar: ainda em aberto, e a
     * encomenda ainda em entrega em mao e por fechar.
     */
    public static function shippingSwitchPayable(ShippingSwitchOffer $offer): bool
    {
        $order = $offer->order;

        return $offer->isOpen()
            && $order->isHandDelivery()
            && ! in_array($order->status, ['delivered', 'cancelled', 'refunded'], true);
    }

    /**
     * A sessao para pagar os portes de uma proposta, ou PROCESSING quando a
     * anterior ja foi submetida. Como o start(): uma sessao viva por
     * proposta, a anterior expira-se antes de abrir outra. O valor e sempre o
     * da proposta (Charge::fromShippingSwitchOffer).
     *
     * A chave de idempotencia muda de cada vez que e preciso uma sessao nova
     * (vem da sessao anterior): repetir o pedido depois de uma resposta
     * perdida devolve a mesma sessao em vez de abrir outra.
     */
    public function startForShippingSwitch(ShippingSwitchOffer $offer, string $returnUrl): string
    {
        $lock = Cache::lock(self::shippingSwitchLockKey($offer), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new StripeException('Já está a ser aberto um pagamento para esta proposta.');
        }

        try {
            return $this->startShippingSwitchLocked($offer->refresh(), $returnUrl);
        } finally {
            $lock->release();
        }
    }

    private function startShippingSwitchLocked(ShippingSwitchOffer $offer, string $returnUrl): string
    {
        if (! self::shippingSwitchPayable($offer->loadMissing('order'))) {
            throw new StripeException('Esta proposta de portes já não está por pagar.');
        }

        $previousId = $offer->stripe_session_id;

        if ($previousId !== null) {
            $previous = $this->stripe->get("checkout/sessions/{$previousId}");

            if (($previous['status'] ?? null) === 'complete') {
                return self::PROCESSING;
            }

            if (($previous['status'] ?? null) === 'open') {
                $this->stripe->post("checkout/sessions/{$previousId}/expire");
            }
        }

        $payload = $this->sessionPayload(Charge::fromShippingSwitchOffer($offer, $returnUrl));

        $session = $this->stripe->post(
            'checkout/sessions',
            $payload,
            "portes-{$offer->getKey()}-session-".($previousId === null ? '1' : substr(sha1($previousId), 0, 12)),
        );

        $offer->forceFill(['stripe_session_id' => (string) $session['id']])->save();

        return (string) $session['url'];
    }

    /**
     * A sessao de uma compra da loja, a partir do retrato. Expira ao fim de
     * `shop.checkout.session_minutes`; o checkout guarda a sessao e a hora a
     * que ela expira. O tranco e a sessao anterior do mesmo carrinho sao do
     * CheckoutService, que chama isto.
     */
    public function startForCheckout(Checkout $checkout, string $successUrl, string $cancelUrl): string
    {
        // Contado outra vez a partir de agora: o minimo do Stripe conta a
        // partir de quando ele cria a sessao (sessionExpiry).
        $checkout->expires_at = self::sessionExpiry($checkout->promo_code_id);

        $payload = $this->sessionPayload(
            Charge::fromCheckout($checkout, $successUrl, $cancelUrl),
            couponKey: "checkout-{$checkout->id}-coupon",
        );

        $session = $this->stripe->post('checkout/sessions', $payload, "checkout-{$checkout->id}-session");

        $checkout->forceFill(['stripe_session_id' => (string) $session['id']])->save();

        return (string) $session['url'];
    }

    /**
     * Quando expira a sessao de uma compra da loja. Uma compra com um codigo
     * limitado segura-o enquanto a sessao se pode pagar (PromoCodeValidator):
     * fica com o minimo do Stripe, para carrinhos abandonados de proposito o
     * segurarem menos tempo (revisao de seguranca de 2026-11-27). O
     * CheckoutService ja a grava ao criar a compra, debaixo do cadeado do
     * codigo: e a partir dai que a compra conta como um uso.
     */
    public static function sessionExpiry(?int $promoCodeId): CarbonImmutable
    {
        $limited = $promoCodeId !== null
            && PromoCode::query()->find($promoCodeId)?->isLimited() === true;

        return CarbonImmutable::now()->addMinutes($limited
            ? self::SHORTEST_SESSION_MINUTES
            : (int) config('shop.checkout.session_minutes'));
    }

    /**
     * O pedido da sessao para pagar uma encomenda. Se houver desconto, cria o
     * cupao.
     *
     * @param  bool  $asLink  O link gerado no backoffice: tudo em `price_data` e os portes numa linha.
     * @param  string|null  $couponKey  A chave de idempotencia do cupao.
     * @return array<string, mixed>
     */
    public function payload(Order $order, string $returnUrl, bool $asLink = false, ?string $couponKey = null): array
    {
        return $this->sessionPayload(Charge::fromOrder($order, $returnUrl), $asLink, $couponKey);
    }

    /**
     * O pedido da sessao para cobrar uma descricao. Se houver desconto, cria
     * o cupao — so depois de conferir que tudo soma o total.
     *
     * @param  bool  $asLink  Tudo em `price_data` e os portes numa linha.
     * @param  string|null  $couponKey  A chave de idempotencia do cupao.
     * @return array<string, mixed>
     */
    public function sessionPayload(Charge $charge, bool $asLink = false, ?string $couponKey = null): array
    {
        $lines = [];
        $sum = 0;

        $currency = strtolower($charge->currency);

        foreach ($charge->lines as $chargeLine) {
            [$line, $amount] = $this->line($chargeLine, $currency, $asLink);
            $lines[] = $line;
            $sum += $amount;
        }

        $linesSum = $sum;

        $payload = [
            'mode' => 'payment',
            'client_reference_id' => $charge->reference,
            'metadata' => $charge->metadata,
            'payment_intent_data' => ['metadata' => $charge->metadata],
            'customer_email' => filled($charge->email) ? $charge->email : null,
            'locale' => 'auto',
            'success_url' => $charge->successUrl,
            'cancel_url' => $charge->cancelUrl,
            'custom_text' => ['submit' => ['message' => $charge->summary]],
        ];

        if ($charge->expiresAt !== null) {
            $payload['expires_at'] = $charge->expiresAt;
        }

        // Os metodos de pagamento sao os ligados no Dashboard do Stripe (a
        // sessao nao leva `payment_method_types`). Sem o Multibanco
        // (App\Shop\MultibancoPolicy) tira-se so esse: uma lista fechada
        // (`payment_method_types: [card, mb_way]`) fazia o Stripe recusar a
        // sessao inteira se o MB WAY nao estivesse ativo na conta, e perdiam-se
        // os outros que o dono ligue (revisao de seguranca de 2026-12-10).
        if (! $charge->multibanco) {
            $payload['excluded_payment_method_types'] = ['multibanco'];
        }

        if ($charge->shippingCents > 0 && $asLink) {
            $lines[] = [
                'quantity' => 1,
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $charge->shippingCents,
                    'product_data' => ['name' => 'Portes de envio'],
                ],
            ];
            $sum += $charge->shippingCents;
        } elseif ($charge->shippingCents > 0) {
            $payload['shipping_options'] = [[
                'shipping_rate_data' => [
                    'type' => 'fixed_amount',
                    'display_name' => Str::limit($charge->shippingName ?: 'Portes', 100, ''),
                    'fixed_amount' => ['amount' => $charge->shippingCents, 'currency' => $currency],
                ],
            ]];
            $sum += $charge->shippingCents;
        }

        // Antes do cupao: uma cobranca que nao soma nao deixa nada criado no
        // Stripe.
        $sum += $charge->extraCents - $charge->couponCents;

        // Um cupao do Stripe so desconta nas linhas, nao nos portes: um
        // desconto maior do que as linhas cobrava mais do que o total.
        if ($sum !== $charge->totalCents || $charge->totalCents <= 0 || $charge->couponCents > $linesSum) {
            throw new StripeException(sprintf(
                'As linhas da %s somam %d cêntimos e o total é %d. Nada foi cobrado.',
                $charge->label,
                $sum,
                $charge->totalCents,
            ));
        }

        if ($charge->totalCents < self::MINIMUM_CENTS) {
            throw new StripeException(sprintf(
                'O total da %s fica abaixo de 0,50 €, o mínimo do Stripe. Nada foi cobrado.',
                $charge->label,
            ));
        }

        if ($charge->extraCents > 0) {
            $lines[] = [
                'quantity' => 1,
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $charge->extraCents,
                    'product_data' => ['name' => Str::limit($charge->extraName ?: 'Ajuste', 250, '')],
                ],
            ];
        }

        if ($charge->couponCents > 0) {
            // As linhas do Stripe nao podem ser negativas: um desconto e um
            // cupao, criado aqui e que so serve uma vez.
            $coupon = $this->stripe->post('coupons', [
                'amount_off' => $charge->couponCents,
                'currency' => $currency,
                'duration' => 'once',
                'max_redemptions' => 1,
                'name' => Str::limit($charge->couponName ?: 'Desconto', 40, ''),
            ], $couponKey);
            $payload['discounts'] = [['coupon' => (string) $coupon['id']]];
        }

        $payload['line_items'] = $lines;

        return $payload;
    }

    /**
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function line(ChargeLine $chargeLine, string $currency, bool $priceData = false): array
    {
        $qty = $chargeLine->qty;
        $unit = intdiv($chargeLine->lineTotalCents, max($qty, 1));

        // Um total que nao se divide pela quantidade (nao acontece hoje, mas
        // um arredondamento futuro fa-lo-ia): vai como uma linha so.
        if ($unit * $qty !== $chargeLine->lineTotalCents) {
            [$qty, $unit] = [1, $chargeLine->lineTotalCents];
        }

        $variant = $chargeLine->variant;
        $product = $variant?->product;
        // Os ids do catalogo so se os da chave em uso: um id do outro modo
        // (teste/producao) fazia o Stripe recusar a sessao inteira.
        if ($variant !== null && $product !== null && Catalog::sellable($product) && $product->stripe_product_id !== null && $this->catalog->idsMatchKey()) {
            // O preco normal da variante: o Price dela, que os relatorios do
            // Stripe agrupam.
            if (! $priceData && $variant->active && $variant->stripe_price_id !== null && $variant->stripe_price_cents === $unit && $qty === $chargeLine->qty) {
                return [['price' => $variant->stripe_price_id, 'quantity' => $qty], $unit * $qty];
            }

            return [[
                'quantity' => $qty,
                'price_data' => ['currency' => $currency, 'unit_amount' => $unit, 'product' => $product->stripe_product_id],
            ], $unit * $qty];
        }

        // Linha livre, ou produto que o Stripe ainda nao conhece.
        return [[
            'quantity' => $qty,
            'price_data' => ['currency' => $currency, 'unit_amount' => $unit, 'product_data' => ['name' => Str::limit($chargeLine->name, 250, '')]],
        ], $unit * $qty];
    }
}
