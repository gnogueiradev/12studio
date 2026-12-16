<?php

namespace App\Email\Templates;

use App\Automations\NewsletterWelcomeAutomation;
use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Email\Locale\MailLocale;
use App\Mail\AbandonedCartMail;
use App\Mail\AbandonedPaymentMail;
use App\Mail\BackInStockMail;
use App\Mail\BrowseAbandonmentMail;
use App\Mail\CareTipsMail;
use App\Mail\FirstOrderAnniversaryMail;
use App\Mail\InvoiceAvailableMail;
use App\Mail\MultibancoExpiringMail;
use App\Mail\NewsletterConfirmationMail;
use App\Mail\NewsletterInviteMail;
use App\Mail\NewsletterWelcomeMail;
use App\Mail\OrderCancelledMail;
use App\Mail\OrderConfirmationMail;
use App\Mail\OrderInProductionMail;
use App\Mail\OrderPaymentReceivedMail;
use App\Mail\OrderRefundedMail;
use App\Mail\OrderShippedMail;
use App\Mail\RepeatOfferMail;
use App\Mail\RepeatOfferReminderMail;
use App\Mail\ReviewRequestMail;
use App\Mail\WelcomePromoCodeMail;
use App\Mail\WinBackMail;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\RepeatOffer;
use App\Models\StockAlert;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * O Mailable de um template do catalogo, para a pre-visualizacao e o envio de
 * teste do backoffice.
 *
 * Com o email de um contacto ("ver como"), usa os dados dele: a ultima
 * encomenda paga nos emails das encomendas, o ultimo codigo pessoal nas
 * ofertas e nas boas-vindas. Sem eles (ou nos emails da newsletter, que nao
 * tem nada da pessoa), usa dados de exemplo feitos em memoria, sem gravar
 * nada, e diz isso (`sample`).
 *
 * Os links de sair, confirmar e gerir nunca sao os verdadeiros: o Mailable
 * leva `inertLinks`, e o endereco de sair ou de confirmar que recebe ja e so
 * o da loja. Um teste nunca leva o link de sair de um cliente.
 *
 * O resultado do `build()` tem nome proprio para quem o recebe o importar
 * (`@phpstan-import-type`) em vez de copiar a lista: com duas copias, um
 * Mailable novo no catalogo entrava so numa e o PHPStan partia na outra.
 *
 * @phpstan-type PreviewMail AbandonedCartMail|AbandonedPaymentMail|BackInStockMail|BrowseAbandonmentMail|CareTipsMail|ReviewRequestMail|MultibancoExpiringMail|OrderConfirmationMail|OrderPaymentReceivedMail|OrderShippedMail|InvoiceAvailableMail|OrderInProductionMail|OrderCancelledMail|OrderRefundedMail|RepeatOfferMail|RepeatOfferReminderMail|WelcomePromoCodeMail|NewsletterConfirmationMail|NewsletterInviteMail|NewsletterWelcomeMail|WinBackMail|FirstOrderAnniversaryMail
 * @phpstan-type PreviewResult array{mail: PreviewMail, sample: bool}
 */
class TemplatePreview
{
    public const VARIANT_DEFAULT = 'default';

    public const VARIANT_MULTIBANCO = 'multibanco';

    /**
     * As variantes de um template (a chave e o rotulo do backoffice).
     *
     * @return array<string, string>
     */
    public static function variants(string $key): array
    {
        TemplateCatalog::get($key);

        return $key === 'order_confirmation'
            ? [self::VARIANT_DEFAULT => 'Paga', self::VARIANT_MULTIBANCO => 'Por pagar no Multibanco']
            : [self::VARIANT_DEFAULT => 'Normal'];
    }

    /**
     * `$overrides` (campo => texto) e o texto proposto, por cima do gravado,
     * so neste Mailable: a pre-visualizacao antes de gravar. Nada muda no
     * container nem na BD.
     *
     * `$locale` e a lingua em que o email sai (a do texto gravado dessa
     * lingua). Os dados de exemplo sao feitos nela: os links da loja levam o
     * prefixo (`link()` do Mailable) e as pecas da montra o nome traduzido; o dinheiro e as datas
     * saem no formato dela (`MailFormat`, nos proprios emails). Os do
     * contacto ficam como estao.
     *
     * `$layout`, nao nulo, e o layout proposto (ja limpo pelo
     * `TemplateLayouts::clean`), so neste Mailable e sem gravar nada; null
     * usa o gravado na lingua (ou o Blade de hoje, sem nenhum).
     * `$withoutLayout` mostra o Blade de hoje mesmo com um layout gravado (a
     * proposta de o tirar); ganha ao `$layout`. Um layout vazio (ou que
     * nada mostra) tambem sai como o Blade de hoje, nunca sem corpo.
     *
     * @param  array<string, string>  $overrides
     * @param  list<array<string, mixed>>|null  $layout
     * @return PreviewResult
     *
     * @throws InvalidArgumentException uma chave ou uma variante que nao existe
     */
    public function build(string $key, ?string $contactEmail, string $variant = self::VARIANT_DEFAULT, array $overrides = [], string $locale = 'pt', ?array $layout = null, bool $withoutLayout = false): array
    {
        if (! array_key_exists($variant, self::variants($key))) {
            throw new InvalidArgumentException("O template {$key} não tem a variante {$variant}.");
        }

        $email = PromoCode::normalizeEmail($contactEmail);
        // O link de sair e o de confirmar: so a loja, mesmo antes do `inertLinks`.
        $shop = (string) config('app.url');

        [$mail, $sample] = match ($key) {
            'order_confirmation' => $this->orderMail(
                // O Multibanco por pagar so existe nos dados de exemplo: a
                // encomenda real da pessoa ja esta paga.
                $variant === self::VARIANT_MULTIBANCO ? null : $email,
                fn (Order $order): OrderConfirmationMail => new OrderConfirmationMail($order),
                $variant === self::VARIANT_MULTIBANCO ? $this->multibancoOrder() : $this->sampleOrder(),
            ),
            'order_payment_received' => $this->orderMail(
                $email,
                fn (Order $order): OrderPaymentReceivedMail => new OrderPaymentReceivedMail($order),
                $this->sampleOrder(),
            ),
            'order_shipped' => $this->orderMail(
                $email,
                fn (Order $order): OrderShippedMail => new OrderShippedMail($order),
                $this->sampleOrder([
                    'status' => 'shipped',
                    'shipped_at' => now(),
                    'tracking_number' => 'RR123456789PT',
                    'tracking_url' => $shop,
                ]),
            ),
            // O link do PDF e inerte (`inertLinks`): nunca o token de alguem.
            'invoice_available' => $this->orderMail(
                $email,
                fn (Order $order): InvoiceAvailableMail => new InvoiceAvailableMail($order),
                $this->sampleOrder(['invoice_number' => 'FR 2026/42', 'invoiced_at' => now()]),
            ),
            'order_in_production' => $this->orderMail(
                $email,
                fn (Order $order): OrderInProductionMail => new OrderInProductionMail($order),
                $this->sampleOrder(['status' => 'in_production']),
            ),
            // A ultima encomenda do contacto nesse estado, ou a de exemplo.
            'order_cancelled' => $this->endedOrderMail(
                $email,
                'cancelled',
                fn (Order $order): OrderCancelledMail => new OrderCancelledMail($order),
                $this->sampleOrder(['status' => 'cancelled', 'cancelled_at' => now()]),
            ),
            'order_refunded' => $this->endedOrderMail(
                $email,
                'refunded',
                fn (Order $order): OrderRefundedMail => new OrderRefundedMail($order),
                $this->sampleOrder(['status' => 'refunded', 'payment_status' => 'refunded']),
            ),
            // Como a variante Multibanco da confirmacao: so dados de exemplo.
            'multibanco_expiring' => [new MultibancoExpiringMail($this->multibancoOrder(1)), true],
            // So dados de exemplo: o checkout de uma compra a meio nao fica
            // ligado a um contacto. O link e a saida sao so a loja.
            'abandoned_payment' => [new AbandonedPaymentMail($this->sampleCheckout(), EmailFamily::CUSTOMER, $shop, $shop), true],
            // So dados de exemplo (um cliente e um carrinho em memoria). O
            // link e a saida sao so a loja.
            'abandoned_cart' => [new AbandonedCartMail(
                (new User)->forceFill(['name' => 'Ana Silva', 'email' => 'cliente@exemplo.pt']),
                [
                    ['name' => 'Vaso Geométrico', 'label' => 'Grande', 'qty' => 2],
                    ['name' => 'Marcador de livro', 'label' => null, 'qty' => 1],
                ],
                EmailFamily::CUSTOMER,
                $shop,
                $shop,
            ), true],
            // So dados de exemplo (sem imagens): o botao e a saida sao so a loja.
            'browse_abandonment' => [new BrowseAbandonmentMail(
                (new User)->forceFill(['name' => 'Ana Silva', 'email' => 'cliente@exemplo.pt']),
                [
                    ['name' => 'Vaso Geométrico', 'url' => $shop, 'image' => null, 'price' => MailFormat::money(1290, $locale)],
                    ['name' => 'Marcador de livro', 'url' => $shop, 'image' => null, 'price' => MailFormat::money(450, $locale)],
                ],
                EmailFamily::CUSTOMER,
                $shop,
                $shop,
            ), true],
            // A ultima encomenda paga do contacto, ou a de exemplo (enviada).
            // A saida e so a loja; o link das opinioes e o gravado, inerte.
            'care_tips' => $this->orderMail(
                $email,
                fn (Order $order): CareTipsMail => new CareTipsMail($order, $shop),
                $this->shippedSampleOrder(),
            ),
            // O envio real leva o link assinado das avaliacoes verificadas; aqui
            // o botao aponta so para a loja (inerte), como os outros links.
            'review_request' => $this->orderMail(
                $email,
                fn (Order $order): ReviewRequestMail => new ReviewRequestMail($order, $shop, $shop),
                $this->shippedSampleOrder(),
            ),
            'win_back' => $this->winBackMail($email, $shop),
            'first_order_anniversary' => $this->anniversaryMail($email, $shop),
            // O ultimo aviso do contacto, ou uma peca de exemplo (so em
            // memoria). O botao e so a loja.
            'back_in_stock' => $this->backInStockMail($email, $shop),
            'repeat_offer', 'repeat_offer_reminder' => $this->offerMail($key, $email, $shop),
            'welcome_promo_code' => $this->welcomeMail($email),
            'newsletter_confirmation' => [new NewsletterConfirmationMail($shop), true],
            'newsletter_invite' => [new NewsletterInviteMail($shop), true],
            // Nada da pessoa (a inscricao so tem o email): sempre de exemplo.
            // As pecas do passo 2 sao as de hoje (so leitura); sem nenhuma na
            // montra, umas de exemplo. A saida e os temas sao so a loja.
            'newsletter_welcome_1' => [new NewsletterWelcomeMail(NewsletterWelcomeAutomation::STEP_STORY, [], false, $shop, $shop), true],
            'newsletter_welcome_2' => [$this->newsletterWelcomeProducts($shop, $locale), true],
            default => throw new InvalidArgumentException("Template desconhecido: {$key}"),
        };

        $mail->inertLinks = true;
        $mail->templateOverrides = $overrides;
        $mail->layoutOverride = $layout;
        $mail->withoutLayout = $withoutLayout;
        $mail->locale($locale);

        return ['mail' => $mail, 'sample' => $sample];
    }

    /**
     * @template TMail of OrderConfirmationMail|OrderPaymentReceivedMail|OrderShippedMail|InvoiceAvailableMail|OrderInProductionMail|CareTipsMail|ReviewRequestMail
     *
     * @param  callable(Order): TMail  $make
     * @return array{0: TMail, 1: bool}
     */
    private function orderMail(?string $email, callable $make, Order $sample): array
    {
        $order = $email === null ? null : Order::query()
            ->whereRaw('lower(trim(email)) = ?', [$email])
            ->where('payment_status', 'paid')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->with('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return $order === null ? [$make($sample), true] : [$make($order), false];
    }

    /**
     * Uma encomenda cancelada ou reembolsada: a ultima do contacto nesse
     * estado, ou a de exemplo.
     *
     * @template TMail of OrderCancelledMail|OrderRefundedMail
     *
     * @param  callable(Order): TMail  $make
     * @return array{0: TMail, 1: bool}
     */
    private function endedOrderMail(?string $email, string $status, callable $make, Order $sample): array
    {
        $order = $email === null ? null : Order::query()
            ->whereRaw('lower(trim(email)) = ?', [$email])
            ->where('status', $status)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return $order === null ? [$make($sample), true] : [$make($order), false];
    }

    /**
     * @return array{0: RepeatOfferMail|RepeatOfferReminderMail, 1: bool}
     */
    private function offerMail(string $key, ?string $email, string $shop): array
    {
        $offer = $email === null ? null : RepeatOffer::query()
            ->where('email', $email)
            ->with(['promoCode', 'order'])
            ->orderByDesc('id')
            ->first();

        $promoCode = $offer?->promoCode;
        $orderNumber = $offer?->order?->order_number;
        $sample = $promoCode === null || $orderNumber === null;

        if ($sample) {
            $promoCode = $this->samplePromoCode([
                'code' => 'VOLTA-ABCD1234',
                'type' => PromoCode::TYPE_PERCENT,
                'value' => 10,
                'expires_at' => now()->addDays(15)->startOfDay(),
                'channel' => PromoCode::CHANNEL_REPEAT,
            ]);
            $orderNumber = '2026-0042';
        }

        $mail = $key === 'repeat_offer'
            ? new RepeatOfferMail($promoCode, (string) $orderNumber, $shop)
            : new RepeatOfferReminderMail($promoCode, (string) $orderNumber, $shop);

        return [$mail, $sample];
    }

    /**
     * O cliente com esse email, ou um de exemplo (so em memoria). O botao e a
     * saida sao so a loja.
     *
     * @return array{0: WinBackMail, 1: bool}
     */
    private function winBackMail(?string $email, string $shop): array
    {
        $user = $email === null ? null : User::query()
            ->customers()
            ->whereRaw('lower(trim(email)) = ?', [$email])
            ->orderBy('id')
            ->first();

        if ($user !== null) {
            return [new WinBackMail($user, $shop, $shop), false];
        }

        return [new WinBackMail((new User)->forceFill(['name' => 'Ana Silva', 'email' => 'cliente@exemplo.pt']), $shop, $shop), true];
    }

    /**
     * O cliente com esse email, ou um de exemplo (so em memoria), a fazer um
     * ano. O botao e a saida sao so a loja.
     *
     * @return array{0: FirstOrderAnniversaryMail, 1: bool}
     */
    private function anniversaryMail(?string $email, string $shop): array
    {
        $user = $email === null ? null : User::query()
            ->customers()
            ->whereRaw('lower(trim(email)) = ?', [$email])
            ->orderBy('id')
            ->first();

        if ($user !== null) {
            return [new FirstOrderAnniversaryMail($user, 1, $shop, $shop), false];
        }

        return [new FirstOrderAnniversaryMail((new User)->forceFill(['name' => 'Ana Silva', 'email' => 'cliente@exemplo.pt']), 1, $shop, $shop), true];
    }

    /** O passo 2 com as pecas de hoje, ou umas de exemplo (so em memoria) sem nenhuma na montra. */
    private function newsletterWelcomeProducts(string $shop, string $locale): NewsletterWelcomeMail
    {
        $products = NewsletterWelcomeAutomation::products(MailLocale::isDefault($locale) ? null : $locale);

        if ($products['products'] === []) {
            $products = ['best_sellers' => true, 'products' => [
                ['name' => 'Vaso Geométrico', 'url' => $shop],
                ['name' => 'Marcador de livro', 'url' => $shop],
            ]];
        }

        return new NewsletterWelcomeMail(NewsletterWelcomeAutomation::STEP_BEST_SELLERS, $products['products'], $products['best_sellers'], $shop, $shop);
    }

    /**
     * @return array{0: BackInStockMail, 1: bool}
     */
    private function backInStockMail(?string $email, string $shop): array
    {
        $alert = $email === null ? null : StockAlert::query()
            ->where('email', $email)
            ->whereHas('variant')
            ->with(['variant.product', 'variant.color', 'variant.material'])
            ->orderByDesc('id')
            ->first();

        if ($alert !== null) {
            return [new BackInStockMail($alert->variant, $shop), false];
        }

        $variant = (new Variant)->forceFill(['size_label' => 'Grande', 'color_id' => null, 'material_id' => null]);
        $variant->setRelation('product', (new Product)->forceFill(['name' => 'Vaso Geométrico', 'slug' => 'vaso-geometrico']));
        $variant->setRelation('color', null);
        $variant->setRelation('material', null);

        return [new BackInStockMail($variant, $shop), true];
    }

    /**
     * @return array{0: WelcomePromoCodeMail, 1: bool}
     */
    private function welcomeMail(?string $email): array
    {
        $promoCode = $email === null ? null : PromoCode::query()
            ->where('channel', PromoCode::CHANNEL_WELCOME)
            ->where('email', $email)
            ->orderByDesc('id')
            ->first();

        if ($promoCode !== null) {
            return [new WelcomePromoCodeMail($promoCode), false];
        }

        return [new WelcomePromoCodeMail($this->samplePromoCode([
            'code' => 'BEMVINDO-XY12',
            'type' => PromoCode::TYPE_FIXED,
            'value' => 500,
            'min_subtotal_cents' => 2000,
            'expires_at' => now()->addDays(60)->startOfDay(),
            'channel' => PromoCode::CHANNEL_WELCOME,
        ])), true];
    }

    /**
     * Uma encomenda de exemplo, so em memoria (os valores das variaveis do
     * catalogo).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function sampleOrder(array $overrides = []): Order
    {
        $order = (new Order)->forceFill([
            'order_number' => '2026-0042',
            'customer_name' => 'Ana Silva',
            'email' => 'cliente@exemplo.pt',
            'status' => 'paid',
            'payment_status' => 'paid',
            'payment_method' => 'card',
            'subtotal_cents' => 4500,
            'promo_code' => 'VERAO10',
            'discount_cents' => 450,
            'shipping_cents' => 200,
            'total_cents' => 4250,
            'shipping_method_name' => 'CTT Expresso',
            'shipping_address' => ['name' => 'Ana Silva', 'line1' => 'Rua das Flores 1', 'postalCode' => '4000-123', 'city' => 'Porto', 'country' => 'PT'],
            'paid_at' => now(),
            'created_at' => now(),
            ...$overrides,
        ]);

        $order->setRelation('items', new Collection([
            (new OrderItem)->forceFill([
                'product_name' => 'Vaso Geométrico',
                'variant_label' => 'Grande',
                'unit_price_cents' => 1500,
                'qty' => 2,
                'line_total_cents' => 3000,
            ]),
            (new OrderItem)->forceFill([
                'product_name' => 'Marcador de livro',
                'variant_label' => null,
                'unit_price_cents' => 1500,
                'qty' => 1,
                'line_total_cents' => 1500,
            ]),
        ]));

        return $order;
    }

    /**
     * A encomenda de exemplo, ja enviada e com a conta do cliente (o nome dos
     * emails de depois do envio e o da conta), so em memoria.
     */
    private function shippedSampleOrder(): Order
    {
        $order = $this->sampleOrder(['status' => 'shipped', 'shipped_at' => now()]);
        $order->setRelation('user', (new User)->forceFill(['name' => 'Ana Silva', 'email' => 'cliente@exemplo.pt']));

        return $order;
    }

    /**
     * Um checkout de exemplo, so em memoria, com os itens da encomenda de
     * exemplo.
     */
    private function sampleCheckout(): Checkout
    {
        return (new Checkout)->forceFill([
            'status' => 'open',
            'items_snapshot' => [
                ['product_name' => 'Vaso Geométrico', 'variant_label' => 'Grande', 'qty' => 2],
                ['product_name' => 'Marcador de livro', 'variant_label' => null, 'qty' => 1],
            ],
        ]);
    }

    /**
     * Por pagar no Multibanco, com a referencia ja guardada e a uns dias de
     * expirar (3 na confirmacao, 1 no aviso de que expira): o
     * `MultibancoReference` usa-a e nunca chama o Stripe.
     */
    private function multibancoOrder(int $expiresInDays = 3): Order
    {
        return $this->sampleOrder([
            'status' => 'pending_payment',
            'payment_status' => 'pending',
            'payment_method' => 'multibanco',
            'paid_at' => null,
            'stripe_payment_intent_id' => 'pi_exemplo',
            'multibanco_reference' => [
                'entity' => '12345',
                'reference' => '123456789',
                'expires_at' => now()->addDays($expiresInDays)->getTimestamp(),
                'voucher_url' => null,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function samplePromoCode(array $attributes): PromoCode
    {
        return (new PromoCode)->forceFill([
            'min_subtotal_cents' => 0,
            'single_use_per_email' => true,
            'max_uses' => 1,
            'uses_count' => 0,
            'email' => 'cliente@exemplo.pt',
            'is_active' => true,
            ...$attributes,
        ]);
    }
}
