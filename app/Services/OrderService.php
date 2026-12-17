<?php

namespace App\Services;

use App\Alerts\Labels;
use App\Alerts\OrderAlerts;
use App\Email\Locale\MailLocale;
use App\Etsy\EtsyHooks;
use App\Events\OrderItemProductionChanged;
use App\Events\OrderStatusChanged;
use App\Jobs\SendMetaPurchase;
use App\Marketing\Attribution;
use App\Marketing\MetaPixel;
use App\Models\GiftCampaign;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemStatusHistory;
use App\Models\OrderStatusHistory;
use App\Models\StockMovement;
use App\Models\Tag;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\CheckoutSignup;
use App\Shop\ShippingSwitchOffers;
use App\Stripe\StripeHooks;
use App\Support\Money;
use App\Support\OrderTotals;
use App\Support\PromoCodeValidation;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Unica via de escrita de estados de encomenda e de producao.
 *
 * Nada aqui e validado apenas na interface: as invariantes entre
 * `payment_status` (o indicador FINANCEIRO) e `status` (o pipeline de
 * fulfilment) vivem neste ficheiro e mais lado nenhum.
 */
class OrderService
{
    /**
     * Ordem do pipeline. As transicoes sao forward-only, mas com saltos
     * (uma encomenda so de artigos em stock salta producao).
     */
    private const PIPELINE = [
        'pending_payment', 'paid', 'in_production', 'ready_to_ship', 'shipped', 'delivered',
    ];

    /** Alcancaveis de qualquer estado nao-terminal; nao tem saida. */
    private const TERMINAL = ['cancelled', 'refunded'];

    /** Estados em que as pecas ja sairam da prateleira para o cliente. */
    private const LEFT_THE_SHOP = ['shipped', 'delivered'];

    /**
     * Percurso de producao de um item que exige impressao. Ao contrario da
     * PIPELINE da encomenda, este anda nos dois sentidos — uma peca que
     * chumba no controlo de qualidade volta a impressora.
     */
    private const PRODUCTION_PIPELINE = [
        'awaiting_production', 'printing', 'quality_check', 'ready',
    ];

    /** Uma encomenda que ja saiu (ou morreu) nao reabre a producao. */
    private const PRODUCTION_LOCKED_ORDER_STATUSES = [
        'shipped', 'delivered', 'cancelled', 'refunded',
    ];

    public function __construct(
        private StockService $stockService,
        private TagService $tagService,
        private OrderAlerts $alerts,
        private EtsyHooks $etsy,
        private OrderTotalsCalculator $totals,
        private PromoCodeValidator $promoCodes,
        private PromoCodeRedeemer $redeemer,
        private StripeHooks $stripe,
        private CheckoutSignup $checkoutSignup,
    ) {}

    /**
     * Numero humano do tipo "2026-0042".
     *
     * `UPDATE ... RETURNING` e um statement unico e atomico — em SQLite o
     * lockForUpdate() e no-op, e derivar o numero de uma contagem de linhas
     * daria buracos e colisoes.
     */
    public function nextOrderNumber(): string
    {
        $year = (int) now()->year;

        DB::table('order_sequences')->insertOrIgnore([
            'year' => $year,
            'last_number' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $rows = DB::select(
            'UPDATE order_sequences SET last_number = last_number + 1 WHERE year = ? RETURNING last_number',
            [$year],
        );

        if ($rows === []) {
            throw new RuntimeException("Nao foi possivel obter o proximo numero de encomenda para {$year}.");
        }

        return sprintf('%d-%04d', $year, (int) $rows[0]->last_number);
    }

    /**
     * Encomenda registada a mao (Vinted, Instagram, presencial). E isto que
     * torna o backoffice o centro de todos os canais: partilha stock,
     * numeracao e quadro de producao com a loja online.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $approvedQuote
     */
    public function createManual(array $data, User $admin, ?array $approvedQuote = null): Order
    {
        return DB::transaction(function () use ($data, $admin, $approvedQuote): Order {
            [$lines, $promo, $totals] = $this->manualPricing($data);

            // Confere os termos aprovados antes de descontar stock ou criar a encomenda.
            if ($approvedQuote !== null && $this->quoteSnapshot($data, $lines, $totals) != $approvedQuote) {
                throw ValidationException::withMessages(['quote' => 'Os artigos, preços ou portes mudaram. Repõe os valores aprovados ou emite um novo orçamento.']);
            }

            $order = Order::query()->create([
                'order_number' => $this->nextOrderNumber(),
                'user_id' => $data['user_id'] ?? null,
                'customer_name' => $data['customer_name'],
                // `?:` e nao `??`: o formulario manda string vazia quando o
                // campo fica por preencher, e "sem email" tem de ter um valor
                // so — senao cada envio de mail passava a testar os dois.
                'email' => ($data['email'] ?? '') ?: null,
                'phone' => $data['phone'] ?? null,
                'nif' => $data['nif'] ?? null,
                'status' => 'pending_payment',
                'payment_method' => $data['payment_method'] ?? null,
                'payment_status' => 'pending',
                'sales_channel' => $data['sales_channel'],
                'external_order_reference' => $data['external_order_reference'] ?? null,
                'created_by_user_id' => $admin->getKey(),
                'promised_ship_on' => $data['promised_ship_on'] ?? null,
                'subtotal_cents' => $totals->subtotalCents,
                'shipping_cents' => $totals->shippingCents,
                'promo_code_id' => $promo?->promoCode?->getKey(),
                'promo_code' => $promo?->promoCode?->code,
                'discount_cents' => $totals->discountCents,
                'total_cents' => $totals->totalCents,
                'currency' => 'EUR',
                'shipping_address' => $this->addressSnapshot($data),
                'shipping_method_name' => $data['shipping_method_name'] ?? null,
                'admin_note' => $data['admin_note'] ?? null,
                'guest_access_token' => Str::random(64),
            ]);

            foreach ($lines as $line) {
                $item = $order->items()->create($line['attributes']);

                // So artigos em stock consomem stock. Made-to-order e custom
                // sao produzidos de novo — o que os limita e a capacidade,
                // nao a prateleira.
                if ($line['variant'] instanceof Variant && $line['attributes']['fulfillment_mode'] === 'in_stock') {
                    $ok = $this->stockService->decrement(
                        $line['variant'],
                        $item->qty,
                        'manual_order',
                        $order,
                        $admin,
                    );

                    if (! $ok) {
                        throw new RuntimeException(
                            "Sem stock suficiente para {$line['variant']->sku}."
                        );
                    }
                }
            }

            $this->recordOrderHistory($order, null, 'pending_payment', $admin, 'Encomenda registada no backoffice.');

            // Antes do pagamento, de proposito: no Discord le-se "nova" e so
            // depois "pagamento registado", pela ordem em que aconteceu. So sai
            // depois do commit — um rollback nao avisa de nada.
            $this->alerts->created($order, $admin);

            // O admin pode registar uma venda ja paga (Vinted garante o
            // pagamento); a transicao passa pelas mesmas invariantes.
            if (($data['payment_status'] ?? 'pending') !== 'pending') {
                $this->setPaymentStatus($order, (string) $data['payment_status'], $admin);
            }

            return $order->refresh();
        });
    }

    /**
     * Encomenda que chega ja feita e ja paga de um mercado (a Etsy): o preco,
     * o comprador e o pagamento sao os de la, nao se discutem ca.
     *
     * Difere da manual em tres coisas. Nao ha autor: foi a importacao. Faltar
     * stock NAO a trava — a venda ja aconteceu e o dinheiro ja foi cobrado —,
     * a encomenda entra marcada com `stock_issue` para alguem resolver. E as
     * linhas trazem o preco que o mercado cobrou, com ou sem variante nossa.
     *
     * `$record` corre dentro da mesma transacao, depois de a encomenda
     * existir: e onde quem importa grava a sua ancora (o recibo), para a
     * encomenda e a ancora nascerem juntas ou nenhuma.
     *
     * @param  array{
     *     sales_channel: string,
     *     payment_method: string,
     *     external_order_reference: string,
     *     customer_name: string,
     *     shipping_address: array<string, mixed>|null,
     *     shipping_cents: int,
     *     adjustment_cents: int,
     *     adjustment_reason: string|null,
     *     stock_reason: string,
     *     note: string,
     *     lines: array<int, array{variant: Variant|null, product_name: string, sku: string|null, qty: int, unit_price_cents: int, personalization: array<string, string>|null}>,
     * }  $data
     * @param  (Closure(Order): void)|null  $record
     */
    public function createFromMarketplace(array $data, ?Closure $record = null): Order
    {
        return DB::transaction(function () use ($data, $record): Order {
            $subtotal = array_sum(array_map(fn (array $line): int => $line['unit_price_cents'] * $line['qty'], $data['lines']));

            $order = Order::query()->create([
                'order_number' => $this->nextOrderNumber(),
                'customer_name' => $data['customer_name'],
                'status' => 'pending_payment',
                'payment_method' => $data['payment_method'],
                'payment_status' => 'pending',
                'sales_channel' => $data['sales_channel'],
                'external_order_reference' => $data['external_order_reference'],
                'subtotal_cents' => $subtotal,
                'shipping_cents' => $data['shipping_cents'],
                'adjustment_cents' => $data['adjustment_cents'],
                'adjustment_reason' => $data['adjustment_reason'],
                'total_cents' => $subtotal + $data['shipping_cents'] + $data['adjustment_cents'],
                'currency' => 'EUR',
                'shipping_address' => $data['shipping_address'],
                'guest_access_token' => Str::random(64),
            ]);

            /** @var array<int, string> $short */
            $short = [];

            foreach ($data['lines'] as $line) {
                $variant = $line['variant'];
                $product = $variant?->product;
                // Sem variante nossa nao se sabe o que e: vai para a producao,
                // que e onde alguem olha para ela.
                $fulfillmentMode = $product === null ? 'made_to_order' : $product->fulfillment_mode;
                $catalogPrice = $variant?->price_cents;

                $item = $order->items()->create([
                    'variant_id' => $variant?->getKey(),
                    'product_name' => $product === null ? $line['product_name'] : $product->name,
                    'variant_label' => $variant?->size_label,
                    'sku' => $variant === null ? $line['sku'] : $variant->sku,
                    'unit_price_cents' => $line['unit_price_cents'],
                    'catalog_unit_price_cents' => $catalogPrice,
                    'price_override_reason' => $catalogPrice !== null && $catalogPrice !== $line['unit_price_cents']
                        ? 'Preço cobrado na '.Labels::of(Labels::SALES_CHANNELS, $data['sales_channel'])
                        : null,
                    'personalization_surcharge_cents' => 0,
                    'qty' => $line['qty'],
                    'line_total_cents' => $line['unit_price_cents'] * $line['qty'],
                    'vat_rate' => $product === null ? (int) config('shop.default_vat_rate', 23) : $product->vat_rate,
                    'personalization' => $line['personalization'] ?: null,
                    'fulfillment_mode' => $fulfillmentMode,
                    'production_status' => $fulfillmentMode === 'in_stock' ? 'not_required' : 'awaiting_production',
                ]);

                if ($variant instanceof Variant && $fulfillmentMode === 'in_stock'
                    && ! $this->takeStock($order, $item, $variant, $data['stock_reason'])) {
                    $short[] = $variant->sku;
                }
            }

            $this->finishCreated($order, $short, $data['note'], $record);

            // Pelas mesmas invariantes de sempre: e o pagamento que decide se
            // a encomenda vai para a producao ou direta para expedicao.
            $this->setPaymentStatus($order, 'paid', null, 'Paga na '.Labels::of(Labels::SALES_CHANNELS, $data['sales_channel']).'.');

            return $order->refresh();
        });
    }

    /**
     * Encomenda de uma compra da loja online, feita do retrato congelado no
     * "Pagar" (o `checkout`) — nunca do carrinho, que pode ter mudado depois.
     *
     * Irma do createFromMarketplace: sem autor nem cliente com conta, e o
     * preco e o que o cliente viu, nao se recalcula. Faltar stock NAO a trava
     * — o Stripe ja cobrou —, entra marcada com `stock_issue`. Se uma linha e
     * de stock ou de producao ficou decidido no retrato, e e isso que conta:
     * uma linha feita por encomenda nao toca no stock, mesmo de um produto
     * que normalmente o tem.
     *
     * Nasce por pagar. Marca-la paga e de quem chama (o aviso do Stripe).
     *
     * @param  array{
     *     user_id?: int|null,
     *     customer_name: string,
     *     email: string,
     *     locale?: string|null,
     *     phone: string|null,
     *     nif: string|null,
     *     shipping_address: array<string, mixed>|null,
     *     subtotal_cents: int,
     *     shipping_cents: int,
     *     discount_cents: int,
     *     promo_code_id: int|null,
     *     promo_code: string|null,
     *     total_cents: int,
     *     note: string,
     *     lines: array<int, array<string, mixed>>,
     *     delivery_method?: string|null,
     *     contact_preference?: string|null,
     *     shipping_method_name?: string|null,
     *     utm_source?: string|null,
     *     utm_medium?: string|null,
     *     utm_campaign?: string|null,
     *     utm_term?: string|null,
     *     utm_content?: string|null,
     *     referrer_host?: string|null,
     * }  $data
     * @param  (Closure(Order): void)|null  $record
     */
    public function createFromStore(array $data, ?Closure $record = null): Order
    {
        return DB::transaction(function () use ($data, $record): Order {
            $order = Order::query()->create([
                'order_number' => $this->nextOrderNumber(),
                'user_id' => $data['user_id'] ?? null,
                'customer_name' => $data['customer_name'],
                'email' => $data['email'],
                'locale' => MailLocale::storable($data['locale'] ?? null),
                'phone' => $data['phone'],
                'nif' => $data['nif'],
                'status' => 'pending_payment',
                'payment_status' => 'pending',
                'sales_channel' => 'website',
                'subtotal_cents' => $data['subtotal_cents'],
                'shipping_cents' => $data['shipping_cents'],
                'delivery_method' => $data['delivery_method'] ?? null,
                'contact_preference' => $data['contact_preference'] ?? null,
                'shipping_method_name' => $data['shipping_method_name'] ?? null,
                'discount_cents' => $data['discount_cents'],
                'promo_code_id' => $data['promo_code_id'],
                'promo_code' => $data['promo_code'],
                'adjustment_cents' => 0,
                'total_cents' => $data['total_cents'],
                'currency' => 'EUR',
                'shipping_address' => $data['shipping_address'],
                'guest_access_token' => Str::random(64),
                'utm_source' => $data['utm_source'] ?? null,
                'utm_medium' => $data['utm_medium'] ?? null,
                'utm_campaign' => $data['utm_campaign'] ?? null,
                'utm_term' => $data['utm_term'] ?? null,
                'utm_content' => $data['utm_content'] ?? null,
                'referrer_host' => $data['referrer_host'] ?? null,
            ]);

            /** @var array<int, string> $short */
            $short = [];

            foreach ($data['lines'] as $line) {
                // Apagada de vez entretanto (raro): a linha fica, sem variante
                // e sem mexer em stock.
                $variant = Variant::query()->find((int) ($line['variant_id'] ?? 0));
                $unitPrice = (int) $line['unit_price_cents'];
                $catalogPrice = $variant?->price_cents;
                // As chaves opcionais do retrato leem-se com um valor por
                // omissao: um checkout aberto antes de um deploy que mude a
                // forma das linhas tem de acabar em encomenda na mesma. As
                // obrigatorias (nome, quantidade, precos) nao.
                $fulfillmentMode = (string) ($line['fulfillment_mode'] ?? 'in_stock');
                $giftCampaignId = is_numeric($line['gift_campaign_id'] ?? null) ? (int) $line['gift_campaign_id'] : null;

                $item = $order->items()->create([
                    'variant_id' => $variant?->getKey(),
                    'product_name' => $line['product_name'],
                    'variant_label' => $line['variant_label'] ?? null,
                    'sku' => $line['sku'] ?? $variant?->sku,
                    'unit_price_cents' => $unitPrice,
                    'catalog_unit_price_cents' => $catalogPrice,
                    'price_override_reason' => match (true) {
                        $giftCampaignId !== null => $this->giftReason($giftCampaignId),
                        $catalogPrice !== null && $catalogPrice !== $unitPrice => 'Preço no momento da compra',
                        default => null,
                    },
                    'gift_campaign_id' => $giftCampaignId,
                    'personalization_surcharge_cents' => (int) ($line['personalization_surcharge_cents'] ?? 0),
                    'qty' => (int) $line['qty'],
                    'line_total_cents' => (int) $line['line_total_cents'],
                    'vat_rate' => (int) ($line['vat_rate'] ?? $variant?->product->vat_rate ?? config('shop.default_vat_rate')),
                    'personalization' => ($line['personalization'] ?? null) ?: null,
                    'image_url' => $line['image_url'] ?? null,
                    'fulfillment_mode' => $fulfillmentMode,
                    'production_status' => $fulfillmentMode === 'in_stock' ? 'not_required' : 'awaiting_production',
                ]);

                if ($variant instanceof Variant && $fulfillmentMode === 'in_stock'
                    && ! $this->takeStock($order, $item, $variant, 'sale')) {
                    $short[] = $variant->sku;
                }
            }

            $this->finishCreated($order, $short, $data['note'], $record);

            return $order->refresh();
        });
    }

    /** Porque a linha vai a 0 €: o brinde de uma campanha (que pode ja nao existir). */
    private function giftReason(int $campaignId): string
    {
        $name = GiftCampaign::query()->whereKey($campaignId)->value('name');

        return is_string($name) ? "Brinde da campanha «{$name}»" : 'Brinde';
    }

    /**
     * Tira da prateleira a quantidade da linha de uma venda que ja aconteceu.
     * Falso quando nao chega: sai o que houver, que e desta encomenda — senao
     * continuava a venda —, e quem chama marca a falta.
     */
    private function takeStock(Order $order, OrderItem $item, Variant $variant, string $reason): bool
    {
        if ($this->stockService->decrement($variant, $item->qty, $reason, $order)) {
            return true;
        }

        $variant->refresh();
        $available = min($item->qty, $variant->stock - $variant->reserved_stock);

        if ($available > 0) {
            $this->stockService->decrement($variant, $available, $reason, $order, null, 'Só havia parte do que foi vendido.');
        }

        return false;
    }

    /**
     * O fim comum de uma encomenda que chega feita de fora (um mercado, a
     * loja online), por esta ordem: a marca de falta de stock, a linha do
     * historico, a ancora de quem a criou (`$record`, na mesma transacao) e
     * os avisos.
     *
     * @param  array<int, string>  $short  as referencias que nao chegaram
     * @param  (Closure(Order): void)|null  $record
     */
    private function finishCreated(Order $order, array $short, string $note, ?Closure $record): void
    {
        if ($short !== []) {
            $order->update(['stock_issue' => true]);
        }

        $this->recordOrderHistory($order, null, 'pending_payment', null, $note);

        if ($record !== null) {
            $record($order);
        }

        $this->alerts->created($order, null);

        if ($short !== []) {
            $this->alerts->soldWithoutStock($order, $short);
        }
    }

    /**
     * As regras das transicoes leem o $order que chegou, carregado antes da
     * transacao. Se entretanto o webhook do Multibanco o deu por pago (ou o
     * comando o cancelou), a copia antiga passava nas regras e a escrita
     * pisava o estado novo: uma encomenda paga e cancelada, com o stock
     * reposto (pen testing de 2026-12-09). Dentro da transacao (IMMEDIATE no
     * SQLite, uma escrita de cada vez) confirma-se que nada mudou.
     *
     * @throws RuntimeException
     */
    private function ensureUnchanged(Order $order): void
    {
        $current = Order::query()->whereKey($order->id)->first(['status', 'payment_status']);

        if ($current === null
            || $current->status !== $order->getOriginal('status')
            || $current->payment_status !== $order->getOriginal('payment_status')) {
            throw new RuntimeException('A encomenda mudou entretanto (por exemplo, o pagamento chegou). Abre-a de novo e repete.');
        }
    }

    /**
     * Transicao de fulfilment. Forward-only, com saltos.
     *
     * `$force` e a unica porta para avancar com pagamento por regularizar —
     * exige nota e fica no historico com o autor.
     */
    public function transitionOrder(
        Order $order,
        string $to,
        ?User $by = null,
        ?string $note = null,
        bool $force = false,
    ): Order {
        if (! in_array($to, Order::STATUSES, true)) {
            throw new RuntimeException("Estado de encomenda desconhecido: {$to}.");
        }

        $from = $order->status;

        if ($from === $to) {
            return $order;
        }

        // A unica saida de um estado terminal: cancelada e depois reembolsada
        // (o cliente desistiu, cancelou-se, e o dinheiro voltou no Stripe ou a
        // mao). Fica "reembolsada" e o cliente recebe o email do reembolso;
        // sem isto o aviso do Stripe so deixava uma nota e o backoffice dava
        // erro a um pagamento que ja tinha gravado.
        $refundAfterCancel = $from === 'cancelled' && $to === 'refunded';

        if (in_array($from, self::TERMINAL, true) && ! $refundAfterCancel) {
            throw new RuntimeException('Uma encomenda cancelada ou reembolsada nao volta a avancar.');
        }

        if (! in_array($to, self::TERMINAL, true)) {
            $fromIndex = array_search($from, self::PIPELINE, true);
            $toIndex = array_search($to, self::PIPELINE, true);

            if ($fromIndex === false || $toIndex === false || $toIndex <= $fromIndex) {
                throw new RuntimeException("Transicao invalida: {$from} -> {$to}.");
            }

            // `paid` e o degrau que o proprio pagamento pisa. Nem o avanco
            // forcado la chega: uma encomenda "com pagamento confirmado" e o
            // pagamento pendente e uma contradicao, e era o que deixava o
            // advanceAfterPayment sem saber o que fazer quando o dinheiro
            // entrava. Para avancar sem pagamento, salta-se este degrau.
            if ($to === 'paid' && ! $order->isPaid()) {
                throw new RuntimeException(
                    'O pagamento confirmado so chega marcando o pagamento como pago — para avancar sem ele, escolhe um estado mais a frente.'
                );
            }

            if (! $order->hasPayment() && ! $force) {
                throw new RuntimeException(
                    'Uma encomenda so avanca depois de paga — usa o avanco manual com nota para forcar.'
                );
            }

            if (! $order->hasPayment() && ($note === null || trim($note) === '')) {
                throw new RuntimeException('O avanco manual com pagamento pendente exige uma nota.');
            }
        }

        $order = DB::transaction(function () use ($order, $from, $to, $by, $note): Order {
            $this->ensureUnchanged($order);

            $attributes = ['status' => $to];

            // Cada estado carimba a sua data uma unica vez.
            $stamp = match ($to) {
                'paid' => 'paid_at',
                'shipped' => 'shipped_at',
                'delivered' => 'delivered_at',
                'cancelled' => 'cancelled_at',
                default => null,
            };

            if ($stamp !== null && $order->{$stamp} === null) {
                $attributes[$stamp] = now();
            }

            // A entrega em mao salta o "enviada": carimba-se tambem o envio,
            // com a mesma hora, para as automacoes que contam pelo `shipped_at`.
            if ($to === 'delivered' && $order->isHandDelivery() && $order->shipped_at === null) {
                $attributes['shipped_at'] = $attributes['delivered_at'] ?? $order->delivered_at;
            }

            $order->update($attributes);

            // O stock volta a prateleira quando a peca nao chegou a sair: um
            // cancelamento, ou um reembolso por inteiro antes do envio. Depois
            // de enviada nao volta sozinha (como na Etsy, EtsyOrderImporter):
            // uma devolucao que chega repoe-se a mao. Cancelada e depois
            // reembolsada nao mexe no stock: o cancelamento ja o decidiu, e
            // se veio de "enviada" as pecas estao com o cliente.
            if (in_array($to, self::TERMINAL, true) && ! in_array($from, [...self::LEFT_THE_SHOP, 'cancelled'], true)) {
                $this->restoreStock($order, $by, $to === 'refunded' ? 'Encomenda reembolsada antes do envio.' : 'Encomenda cancelada.');
            }

            $this->recordOrderHistory($order, $from, $to, $by, $note);

            // Uma encomenda que fecha (enviada, entregue em mao, cancelada,
            // reembolsada) ja nao espera pelo cliente: retira-se a proposta de
            // envio por CTT, e a sessao dos portes com ela.
            if (in_array($to, ShippingSwitchOffers::CLOSED, true)) {
                $open = $order->openShippingSwitchOffer();

                if ($open !== null) {
                    app(ShippingSwitchOffers::class)->withdraw($open, $by);
                }
            }

            $order->refresh();

            // Sai depois do commit (o de fora, se quem chama abriu uma
            // transacao): uma transicao desfeita nao manda email nenhum.
            OrderStatusChanged::dispatch($order, $from, $to);

            return $order;
        });

        $this->alerts->transitioned(
            $order,
            $from,
            $to,
            $by,
            $note,
            forced: $force && ! $order->hasPayment() && ! in_array($to, self::TERMINAL, true),
        );

        if ($to === 'cancelled') {
            $this->stripe->sessionOutdated($order);
        }

        // O aviso de expedicao sai pelo listener do `OrderStatusChanged`
        // (App\Listeners\SendOrderShippedMail), depois do commit.

        // Uma encomenda da Etsy: quem avisa o comprador e a Etsy, e e preciso
        // dizer-lhe que saiu. Numa tarefa, depois do commit.
        if ($to === 'shipped') {
            $this->etsy->orderShipped($order);
        }

        return $order;
    }

    /**
     * O indicador financeiro. Marcar como pago e o que desbloqueia o
     * pipeline — e o que decide se a encomenda vai para producao ou direta
     * para expedicao.
     *
     * `$hold`: pago, mas parado em "paga" ate o dono ver (o valor pago nao
     * bate com o total). Um codigo que se esgotou antes deste pagamento
     * tambem a retem (revisao de seguranca de 2026-11-27).
     */
    public function setPaymentStatus(
        Order $order,
        string $paymentStatus,
        ?User $by = null,
        ?string $note = null,
        bool $hold = false,
    ): Order {
        if (! in_array($paymentStatus, Order::PAYMENT_STATUSES, true)) {
            throw new RuntimeException("Estado de pagamento desconhecido: {$paymentStatus}.");
        }

        if ($order->payment_status === $paymentStatus) {
            return $order;
        }

        $previous = $order->payment_status;

        DB::transaction(function () use ($order, $paymentStatus, $previous, $by, $note, &$hold): void {
            $this->ensureUnchanged($order);

            $attributes = ['payment_status' => $paymentStatus];

            if ($paymentStatus === 'paid' && $order->paid_at === null) {
                $attributes['paid_at'] = now();
            }

            $order->update($attributes);

            // A primeira vez que fica paga: a que clique num email se deve a
            // compra. Um erro la fica no relatorio e nao toca no pagamento.
            if (isset($attributes['paid_at'])) {
                Attribution::assign($order);

                // A compra para a Conversions API da Meta, depois do commit e
                // so com Pixel e token: sem consentimento o job nao manda nada.
                if (MetaPixel::serverEnabled() && $order->sales_channel === 'website') {
                    SendMetaPurchase::dispatch((int) $order->getKey())->afterCommit();
                }
            }

            $this->recordOrderHistory(
                $order,
                $order->status,
                $order->status,
                $by,
                trim(sprintf('Pagamento: %s -> %s. %s', $previous, $paymentStatus, $note ?? '')),
            );

            // Aqui, e nao no webhook: as vendas pagas em MB WAY ou em dinheiro
            // marcam-se a mao e gastam o codigo na mesma.
            if ($paymentStatus === 'paid') {
                $problem = $this->redeemer->redeem($order);

                if ($problem !== null) {
                    $this->notePayment($order, "O uso do código {$order->promo_code} não ficou registado. {$problem}");
                    $hold = true;
                }
            }
        });

        $order->refresh();

        $this->alerts->paymentChanged($order, $previous, $by, $note);

        // A caixa de novidades e ofertas do finalizar inscreve so agora, na
        // passagem para paga (o cartao e o Multibanco pago mais tarde passam
        // os dois por aqui). Depois do commit (o do aviso do Stripe, se for
        // ele a chamar): um pagamento desfeito nao inscreve ninguem, e uma
        // falha da newsletter fica no relatorio sem tocar no pagamento.
        if ($previous !== 'paid' && $paymentStatus === 'paid') {
            DB::afterCommit(function () use ($order): void {
                try {
                    $this->checkoutSignup->afterPayment($order);
                } catch (Throwable $exception) {
                    // Sem a mensagem: pode trazer o email (os bindings do SQL).
                    // O sitio onde nasceu chega para a ir procurar.
                    report(new RuntimeException("A inscrição na newsletter da encomenda {$order->getKey()} falhou (".$exception::class.' em '.$exception->getFile().':'.$exception->getLine().').'));
                }
            });
        }

        // Pago por outra via: o link que ficou aberto cobrava segunda vez.
        if ($paymentStatus === 'paid') {
            $this->stripe->sessionOutdated($order);
        }

        return match ($paymentStatus) {
            'paid' => $this->advanceAfterPayment($order, $by, $hold),
            'failed' => $this->transitionOrder($order, 'cancelled', $by, 'Pagamento falhou.'),
            'refunded' => $this->transitionOrder($order, 'refunded', $by, 'Pagamento reembolsado.'),
            default => $order,
        };
    }

    /**
     * Uma nota de pagamento no historico, sem mexer em estado nenhum: o que
     * chegou do Stripe e nao muda a encomenda (um Multibanco a espera, um
     * pagamento que falhou e que o cliente pode tentar outra vez).
     */
    public function notePayment(Order $order, string $note): void
    {
        $this->recordOrderHistory($order, $order->status, $order->status, null, $note);
    }

    /**
     * Ajuste ao valor final: um desconto acordado a posteriori (negativo) ou
     * um extra combinado a parte (positivo).
     *
     * O `total_cents` continua a ser SEMPRE calculado — subtotal - desconto +
     * portes + ajuste — e nunca escrito a mao. E ele que o dashboard e a ficha de
     * cliente somam em SQL; guardar o ajuste sem o refletir aqui era pôr
     * quatro agregacoes a aprender a soma-lo, cada uma podendo ficar para
     * tras.
     */
    public function setAdjustment(
        Order $order,
        int $adjustmentCents,
        ?string $reason,
        ?User $by = null,
    ): Order {
        if (in_array($order->status, self::TERMINAL, true)) {
            throw new RuntimeException('Uma encomenda cancelada ou reembolsada nao muda de valor.');
        }

        // Zero nao tem motivo: repor o ajuste apaga a justificacao com ele.
        // Um motivo orfao, a explicar um desconto que ja nao existe, e pior
        // do que motivo nenhum.
        $reason = $adjustmentCents === 0 ? null : $reason;

        if ($adjustmentCents === $order->adjustment_cents && $reason === $order->adjustment_reason) {
            return $order;
        }

        $previousTotal = $order->total_cents;
        $total = $this->totals->calculate(
            $order->subtotal_cents,
            $order->discount_cents,
            $order->shipping_cents,
            $adjustmentCents,
        )->totalCents;

        if ($total < 0) {
            throw new RuntimeException('O ajuste nao pode deixar o total negativo.');
        }

        DB::transaction(function () use ($order, $adjustmentCents, $reason, $previousTotal, $total, $by): void {
            $order->update([
                'adjustment_cents' => $adjustmentCents,
                'adjustment_reason' => $reason,
                'total_cents' => $total,
            ]);

            // `from === to`: isto nao e uma transicao de pipeline, e um
            // evento a registar na mesma timeline — o setPaymentStatus usa
            // exatamente o mesmo truque.
            $this->recordOrderHistory(
                $order,
                $order->status,
                $order->status,
                $by,
                trim(sprintf(
                    'Total ajustado: %s -> %s (%s%s). %s',
                    Money::toDecimal($previousTotal),
                    Money::toDecimal($total),
                    $adjustmentCents > 0 ? '+' : '',
                    Money::toDecimal($adjustmentCents),
                    $reason ?? '',
                )),
            );
        });

        $order->refresh();

        $this->alerts->adjusted($order, $previousTotal, $by);

        if ($order->total_cents !== $previousTotal) {
            $this->stripe->sessionOutdated($order);
        }

        return $order;
    }

    /**
     * Producao ao nivel do item. Quando o ultimo item fica pronto, a
     * encomenda avanca sozinha para ready_to_ship — e quando um item recua,
     * volta atras sozinha pelo mesmo motivo.
     *
     * Ao contrario do pipeline da encomenda, o de producao anda nos dois
     * sentidos: uma peca que chumba no controlo de qualidade volta a
     * impressora. `not_required` continua fora disto — nao e um degrau do
     * percurso, e a marca de que a peca nunca passa pelo quadro.
     */
    public function setItemProductionStatus(
        OrderItem $item,
        string $to,
        ?User $by = null,
        ?string $note = null,
    ): OrderItem {
        if (! in_array($to, OrderItem::PRODUCTION_STATUSES, true)) {
            throw new RuntimeException("Estado de producao desconhecido: {$to}.");
        }

        $from = $item->production_status;

        if ($from === 'not_required' || $to === 'not_required') {
            throw new RuntimeException('Itens em stock nao passam pelo quadro de producao.');
        }

        $fromIndex = array_search($from, self::PRODUCTION_PIPELINE, true);
        $toIndex = array_search($to, self::PRODUCTION_PIPELINE, true);

        if ($fromIndex === false || $toIndex === false) {
            throw new RuntimeException("Transicao de producao invalida: {$from} -> {$to}.");
        }

        // Largar um cartao na coluna onde ja estava nao e erro nenhum.
        if ($fromIndex === $toIndex) {
            return $item;
        }

        if ($toIndex < $fromIndex) {
            $this->assertProductionCanReopen($item->order);
        }

        DB::transaction(function () use ($item, $from, $to, $by, $note): void {
            $item->update(['production_status' => $to]);

            OrderItemStatusHistory::query()->create([
                'order_item_id' => $item->getKey(),
                'from_status' => $from,
                'to_status' => $to,
                'changed_by_user_id' => $by?->getKey(),
                'note' => $note,
            ]);

            // Depois do commit, como o `OrderStatusChanged`.
            OrderItemProductionChanged::dispatch($item, $from, $to);
        });

        $order = $item->order->refresh();

        // Antes do avanco automatico: "item pronto" chega antes de "encomenda
        // pronta a enviar".
        $this->alerts->itemProductionChanged($item->refresh(), $from, $to, $by, $note);

        if ($toIndex > $fromIndex) {
            $this->autoAdvanceWhenAllReady($order, $by);
        } else {
            $this->reopenProductionWhenNotReady($order, $by);
        }

        return $item->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateDetails(Order $order, array $data): Order
    {
        $order->update([
            'admin_note' => $data['admin_note'] ?? null,
            'tracking_number' => $data['tracking_number'] ?? null,
            'tracking_url' => $data['tracking_url'] ?? null,
            'shipping_method_name' => $data['shipping_method_name'] ?? null,
        ]);

        // Ao contrario do cliente e do produto, aqui nao ha "nao mexer": este
        // form submete os campos todos de uma vez, portanto etiquetas ausentes
        // sao etiquetas apagadas — que e o que o admin acabou de fazer no ecra.
        /** @var array<int, string> $tags */
        $tags = $data['tags'] ?? [];

        $order->tags()->sync($this->tagService->idsFor(Tag::SCOPE_ORDER, $tags));

        return $order;
    }

    /**
     * So os campos do envio. O updateDetails serve o formulario inteiro (apaga
     * a nota e resincroniza as etiquetas com o que vier); quem so quer gravar
     * um numero de seguimento nao pode levar isso atras.
     *
     * So mexe nas chaves que vierem.
     *
     * @param  array{tracking_number?: string|null, tracking_url?: string|null, shipping_method_name?: string|null}  $data
     */
    public function setTracking(Order $order, array $data): Order
    {
        $order->update(array_intersect_key($data, array_flip(['tracking_number', 'tracking_url', 'shipping_method_name'])));

        return $order;
    }

    /**
     * Pago: itens em stock nao param em producao; qualquer item por produzir
     * leva a encomenda inteira para `in_production`.
     */
    private function advanceAfterPayment(Order $order, ?User $by, bool $hold = false): Order
    {
        // `paid` tambem conta: e onde ficaram as encomendas forcadas para ali
        // a mao antes de o transitionOrder o recusar. Sem isto, marcar-lhes o
        // pagamento nao as tirava do sitio.
        if (! in_array($order->status, ['pending_payment', 'paid'], true)) {
            return $order;
        }

        if ($order->status === 'pending_payment') {
            $order = $this->transitionOrder($order, 'paid', $by, $hold
                ? 'Pagamento confirmado. Retida: confirma o pagamento e o desconto antes de produzir.'
                : 'Pagamento confirmado.');
        }

        if ($hold) {
            return $order;
        }

        $needsProduction = $order->items()
            ->where('production_status', '!=', 'not_required')
            ->exists();

        return $this->transitionOrder(
            $order,
            $needsProduction ? 'in_production' : 'ready_to_ship',
            $by,
            $needsProduction ? 'Itens enviados para producao.' : 'Sem producao necessaria.',
        );
    }

    private function autoAdvanceWhenAllReady(Order $order, ?User $by): void
    {
        if ($order->status !== 'in_production') {
            return;
        }

        $pending = $order->items()
            ->whereNotIn('production_status', ['not_required', 'ready'])
            ->exists();

        if (! $pending) {
            $this->transitionOrder($order, 'ready_to_ship', $by, 'Todos os itens prontos.');
        }
    }

    /**
     * Um item so recua enquanto a encomenda ainda ca esta. Depois de
     * expedida a producao ja nao e reversivel: a peca saiu pela porta.
     */
    private function assertProductionCanReopen(Order $order): void
    {
        if (in_array($order->status, self::PRODUCTION_LOCKED_ORDER_STATUSES, true)) {
            throw new RuntimeException(
                'Uma encomenda ja expedida ou fechada nao volta a producao.'
            );
        }
    }

    /**
     * Simetrico do autoAdvanceWhenAllReady: se um item recuou e a encomenda
     * ja se dava por pronta a enviar, tem de voltar a producao — senao
     * ficava listada como pronta com uma peca por acabar.
     *
     * Nao passa pelo transitionOrder de proposito. Esse valida contra a
     * PIPELINE com `$toIndex <= $fromIndex` e recusaria qualquer recuo; esta
     * e a UNICA reversao sancionada no ficheiro e liga so estes dois estados
     * exatos. `ready_to_ship` nao carimba data nenhuma, por isso nao ha
     * timestamp a desfazer. Como o transitionOrder, despacha o
     * `OrderStatusChanged` (depois do commit), so quando o estado mudou.
     */
    private function reopenProductionWhenNotReady(Order $order, ?User $by): void
    {
        if ($order->status !== 'ready_to_ship') {
            return;
        }

        $pending = $order->items()
            ->whereNotIn('production_status', ['not_required', 'ready'])
            ->exists();

        if (! $pending) {
            return;
        }

        DB::transaction(function () use ($order, $by): void {
            $order->update(['status' => 'in_production']);

            if (! $order->wasChanged('status')) {
                return;
            }

            $this->recordOrderHistory(
                $order,
                'ready_to_ship',
                'in_production',
                $by,
                'Um item voltou a producao.',
            );

            OrderStatusChanged::dispatch($order, 'ready_to_ship', 'in_production');
        });
    }

    /**
     * Cancelar devolve a prateleira o que dela saiu — e so isso.
     *
     * "O que saiu" le-se dos movimentos de stock desta encomenda, e nao das
     * quantidades das linhas: uma encomenda que entrou de um mercado sem
     * haver stock (`stock_issue`) tem linhas mas nunca descontou nada, e
     * devolver-lhe a quantidade da linha punha na prateleira pecas que nunca
     * existiram. Pela mesma conta, cancelar duas vezes nao devolve duas: o
     * saldo dos movimentos ja esta a zero.
     */
    private function restoreStock(Order $order, ?User $by, string $note = 'Encomenda cancelada.'): void
    {
        $taken = StockMovement::query()
            ->where('order_id', $order->getKey())
            ->selectRaw('variant_id, sum(delta) as net')
            ->groupBy('variant_id')
            ->pluck('net', 'variant_id');

        // Sem movimento nenhum ligado a encomenda. Se entrou marcada por falta
        // de stock, e porque nada saiu: nao ha o que devolver. Senao sao
        // dados sem esse registo, e vale a regra antiga — a quantidade das
        // linhas em stock —, para um cancelamento nunca deixar de repor.
        if ($taken->isEmpty()) {
            if (! $order->stock_issue) {
                $this->restoreStockByLines($order, $by, $note);
            }

            return;
        }

        foreach ($taken as $variantId => $net) {
            $variant = Variant::query()->find($variantId);

            // Saldo negativo = ainda ha pecas desta encomenda fora da prateleira.
            if ($variant instanceof Variant && (int) $net < 0) {
                $this->stockService->increment($variant, -(int) $net, 'restock_cancel', $order, $by, $note);
            }
        }
    }

    private function restoreStockByLines(Order $order, ?User $by, string $note): void
    {
        $items = $order->items()
            ->whereNotNull('variant_id')
            ->where('fulfillment_mode', 'in_stock')
            ->with('variant')
            ->get();

        foreach ($items as $item) {
            if ($item->variant instanceof Variant) {
                $this->stockService->increment($item->variant, $item->qty, 'restock_cancel', $order, $by, $note);
            }
        }
    }

    private function recordOrderHistory(
        Order $order,
        ?string $from,
        string $to,
        ?User $by,
        ?string $note,
    ): void {
        OrderStatusHistory::query()->create([
            'order_id' => $order->getKey(),
            'from_status' => $from,
            'to_status' => $to,
            'changed_by_user_id' => $by?->getKey(),
            'note' => $note === null || trim($note) === '' ? null : Str::limit(trim($note), 300, ''),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function manualQuote(array $data): array
    {
        [$lines, , $totals] = $this->manualPricing($data);

        return $this->quoteSnapshot($data, $lines, $totals);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{array<int, array{variant: Variant|null, attributes: array<string, mixed>, line_total_cents: int}>, PromoCodeValidation|null, OrderTotals}
     */
    private function manualPricing(array $data): array
    {
        $lines = $this->resolveLines($data['items']);
        $subtotal = array_sum(array_column($lines, 'line_total_cents'));
        $promo = $this->validPromoCode($data, $subtotal);

        return [$lines, $promo, $this->totals->calculate(
            $subtotal,
            $promo->discountCents ?? 0,
            Money::fromDecimal((string) ($data['shipping_price'] ?? '0')),
        )];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array{attributes: array<string, mixed>}>  $lines
     * @return array<string, mixed>
     */
    private function quoteSnapshot(array $data, array $lines, OrderTotals $totals): array
    {
        return [
            'items' => array_map(static fn (array $line): array => [
                'variantId' => $line['attributes']['variant_id'],
                'name' => $line['attributes']['product_name'],
                'label' => $line['attributes']['variant_label'],
                'qty' => $line['attributes']['qty'],
                'unitCents' => $line['attributes']['unit_price_cents'],
                'totalCents' => $line['attributes']['line_total_cents'],
                'vatRate' => $line['attributes']['vat_rate'],
            ], $lines),
            'shippingMethod' => ($data['shipping_method_name'] ?? null) ?: null,
            'subtotalCents' => $totals->subtotalCents,
            'shippingCents' => $totals->shippingCents,
            'discountCents' => $totals->discountCents,
            'totalCents' => $totals->totalCents,
        ];
    }

    /**
     * O codigo escolhido no formulario, ja validado contra o subtotal e o email
     * desta encomenda. A recusa sai por baixo do campo, como os outros erros.
     *
     * @param  array<string, mixed>  $data
     */
    private function validPromoCode(array $data, int $subtotal): ?PromoCodeValidation
    {
        if (blank($data['promo_code'] ?? null)) {
            return null;
        }

        $promo = $this->promoCodes->validate(
            (string) $data['promo_code'],
            $subtotal,
            isset($data['email']) ? (string) $data['email'] : null,
            ['source' => 'manual_order'],
        );

        if (! $promo->valid) {
            throw ValidationException::withMessages(['promo_code' => (string) $promo->message]);
        }

        return $promo;
    }

    /**
     * Resolve cada linha do formulario: variante do catalogo (preco vindo da
     * BD, nunca do cliente) ou linha livre para vendas fora do catalogo.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{variant: Variant|null, attributes: array<string, mixed>, line_total_cents: int}>
     */
    private function resolveLines(array $items): array
    {
        $lines = [];

        foreach ($items as $item) {
            $variant = null;
            $catalogPrice = null;
            $qty = (int) $item['qty'];
            $unitPrice = Money::fromDecimal((string) $item['unit_price']);
            $lineTotal = $unitPrice * $qty;

            if (empty($item['variant_id'])) {
                // Linha livre: tudo o que aparece na encomenda vem do que o
                // admin escreveu.
                $fulfillmentMode = (string) ($item['fulfillment_mode'] ?? 'in_stock');
                $vatRate = (int) ($item['vat_rate'] ?? config('shop.default_vat_rate', 23));
                $productName = (string) $item['product_name'];
                $variantLabel = ($item['variant_label'] ?? null) ?: null;
                $sku = ($item['sku'] ?? null) ?: null;
            } else {
                // Do catalogo: os dados vem SEMPRE da BD. Um `size_label`
                // vazio fica vazio — nunca cai para o texto livre da linha.
                $variant = Variant::query()->with('product')->findOrFail((int) $item['variant_id']);

                // A rede por baixo do StoreManualOrderRequest: a variante de
                // um produto apagado continua a existir, vende-lo e que nao.
                if ($variant->product->trashed()) {
                    throw new RuntimeException("O produto de {$variant->sku} foi apagado.");
                }

                $catalogPrice = $variant->price_cents;
                $fulfillmentMode = $variant->product->fulfillment_mode;
                $vatRate = $variant->product->vat_rate;
                $productName = $variant->product->name;
                $variantLabel = $variant->size_label;
                $sku = $variant->sku;
            }

            $lines[] = [
                'variant' => $variant,
                'line_total_cents' => $lineTotal,
                'attributes' => [
                    'variant_id' => $variant?->getKey(),
                    'product_name' => $productName,
                    'variant_label' => $variantLabel,
                    'sku' => $sku,
                    'unit_price_cents' => $unitPrice,
                    'catalog_unit_price_cents' => $catalogPrice,
                    'price_override_reason' => ($catalogPrice !== null && $catalogPrice !== $unitPrice)
                        ? $item['price_override_reason']
                        : null,
                    'personalization_surcharge_cents' => 0,
                    'qty' => $qty,
                    'line_total_cents' => $lineTotal,
                    'vat_rate' => $vatRate,
                    'fulfillment_mode' => $fulfillmentMode,
                    'production_status' => $fulfillmentMode === 'in_stock'
                        ? 'not_required'
                        : 'awaiting_production',
                ],
            ];
        }

        return $lines;
    }

    /**
     * Snapshot imutavel: editar a morada do cliente mais tarde nunca pode
     * reescrever para onde esta encomenda foi enviada.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function addressSnapshot(array $data): ?array
    {
        if (empty($data['line1'])) {
            return null;
        }

        return [
            'name' => $data['customer_name'],
            'line1' => $data['line1'],
            // O MCP so traz os campos que recebeu (validated()): sem a linha 2
            // ou o telefone, a chave nem existe.
            'line2' => ($data['line2'] ?? null) ?: null,
            'postalCode' => $data['postal_code'] ?? null,
            'city' => $data['city'] ?? null,
            'country' => $data['country'] ?? 'PT',
            'phone' => ($data['phone'] ?? null) ?: null,
        ];
    }
}
