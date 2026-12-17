<?php

namespace App\Models;

use App\Concerns\HasTags;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $order_number
 * @property int|null $user_id
 * @property string $customer_name
 * @property string|null $email
 * @property string|null $locale A lingua da montra em que se comprou (copiada do checkout)
 * @property string|null $phone
 * @property string|null $nif
 * @property string|null $delivery_method 'post' (CTT) ou 'hand' (em mao); nulo vale correio
 * @property string|null $contact_preference Como contactar para a entrega em mao: phone, whatsapp ou email
 * @property string $status
 * @property string|null $payment_method
 * @property string $payment_status
 * @property string $sales_channel
 * @property string|null $external_order_reference
 * @property int|null $created_by_user_id
 * @property string|null $stripe_session_id
 * @property string|null $stripe_payment_intent_id
 * @property array{entity: string, reference: string, expires_at: int, voucher_url: string|null}|null $multibanco_reference
 * @property int $subtotal_cents
 * @property int $shipping_cents
 * @property int $adjustment_cents
 * @property string|null $adjustment_reason
 * @property int|null $promo_code_id
 * @property string|null $promo_code
 * @property int $discount_cents
 * @property Carbon|null $promised_ship_on
 * @property int|null $shipping_cost_cents
 * @property int|null $payment_fee_cents
 * @property int|null $other_cost_cents
 * @property int $total_cents
 * @property string $currency
 * @property array<string, mixed>|null $shipping_address
 * @property array<string, mixed>|null $billing_address
 * @property string|null $shipping_method_name
 * @property string|null $tracking_number
 * @property string|null $tracking_url
 * @property Carbon|null $paid_at
 * @property Carbon|null $shipped_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $cancelled_at
 * @property string|null $admin_note
 * @property bool $stock_issue
 * @property bool $mail_muted
 * @property string $guest_access_token
 * @property string|null $invoice_provider
 * @property string|null $invoice_external_id
 * @property string|null $invoice_number
 * @property string|null $invoice_url
 * @property Carbon|null $invoiced_at
 * @property string|null $invoice_path O PDF da fatura no disco privado `local`; nunca sai para o cliente
 * @property Carbon|null $invoice_emailed_at Quando o link da fatura seguiu por email
 * @property int|null $attribution_link_id
 * @property string|null $attribution_source_type
 * @property int|null $attribution_source_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'order_number', 'user_id', 'customer_name', 'email', 'phone', 'nif',
    'status', 'payment_method', 'payment_status', 'sales_channel',
    'external_order_reference', 'created_by_user_id', 'stripe_session_id',
    'stripe_payment_intent_id', 'subtotal_cents', 'shipping_cents',
    'adjustment_cents', 'adjustment_reason', 'promo_code_id', 'promo_code', 'discount_cents',
    'total_cents', 'currency', 'shipping_address', 'billing_address',
    'shipping_method_name', 'tracking_number', 'tracking_url', 'paid_at',
    'shipped_at', 'delivered_at', 'cancelled_at', 'admin_note', 'stock_issue',
    'guest_access_token', 'invoice_provider', 'invoice_external_id',
    'invoice_number', 'invoice_url', 'invoiced_at', 'invoice_path', 'invoice_emailed_at',
    'attribution_link_id', 'attribution_source_type', 'attribution_source_id',
    'promised_ship_on', 'shipping_cost_cents', 'payment_fee_cents', 'other_cost_cents',
    'locale', 'delivery_method', 'contact_preference',
    'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'referrer_host',
])]
#[Hidden(['guest_access_token', 'invoice_path'])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    use HasTags;

    /**
     * O default da coluna, tambem em memoria: as contas do total leem-no antes
     * de a encomenda acabada de criar voltar da base de dados.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['discount_cents' => 0];

    public function isHandDelivery(): bool
    {
        return $this->delivery_method === self::DELIVERY_HAND;
    }

    /**
     * O link do PDF da fatura (`/fatura/{id}/{assinatura}`), null sem PDF.
     * Nunca o guest_access_token: esse e o do /pagar, que anda por DMs, e a
     * fatura tem nome, NIF e morada. A assinatura leva o caminho do PDF, por
     * isso o link morre quando o PDF e substituido ou removido.
     */
    public function invoiceDownloadUrl(): ?string
    {
        return $this->invoice_path === null
            ? null
            : route('invoice.download', ['order' => $this->id, 'signature' => $this->invoiceSignature()]);
    }

    /** Confere a assinatura do link da fatura (tempo constante). */
    public function hasInvoiceSignature(string $signature): bool
    {
        return $this->invoice_path !== null && hash_equals($this->invoiceSignature(), $signature);
    }

    /** O email da fatura: com email e fora da Etsy (quem fala com o comprador e ela). */
    public function canReceiveInvoiceEmail(): bool
    {
        return filled($this->email) && $this->sales_channel !== 'etsy';
    }

    private function invoiceSignature(): string
    {
        return hash_hmac('sha256', 'invoice:'.$this->id.':'.$this->invoice_path, (string) config('app.key'));
    }

    public function tagScope(): string
    {
        return Tag::SCOPE_ORDER;
    }

    // Pipeline de fulfilment. O indicador FINANCEIRO e payment_status;
    // as invariantes entre os dois vivem no OrderService (Fase 4) e sao a
    // UNICA via de transicao — nunca validar so na interface.
    public const STATUSES = [
        'pending_payment', 'paid', 'in_production', 'ready_to_ship',
        'shipped', 'delivered', 'cancelled', 'refunded',
    ];

    public const PAYMENT_STATUSES = [
        'pending', 'paid', 'partially_refunded', 'refunded', 'failed',
    ];

    public const PAYMENT_METHODS = [
        'card', 'multibanco', 'mbway', 'cash', 'bank_transfer', 'vinted', 'etsy', 'other',
    ];

    public const DELIVERY_POST = 'post';

    public const DELIVERY_HAND = 'hand';

    /** O que a encomenda diz no campo do envio quando e entregue em mao. */
    public const HAND_DELIVERY_METHOD_NAME = 'Entrega em mão — Gaia';

    public const CONTACT_PREFERENCES = ['phone', 'whatsapp', 'email'];

    public const SALES_CHANNELS = ['website', 'vinted', 'instagram', 'etsy', 'manual'];

    // O que se pode escolher ao registar uma encomenda A MAO. Sem a Etsy: as
    // encomendas dela entram sozinhas (EtsyOrderImporter), e uma registada a
    // mao entrava duas vezes e descia o stock duas vezes.
    public const MANUAL_PAYMENT_METHODS = [
        'card', 'multibanco', 'mbway', 'cash', 'bank_transfer', 'vinted', 'other',
    ];

    public const MANUAL_SALES_CHANNELS = ['website', 'vinted', 'instagram', 'manual'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subtotal_cents' => 'integer',
            'shipping_cents' => 'integer',
            'adjustment_cents' => 'integer',
            'discount_cents' => 'integer',
            'total_cents' => 'integer',
            'shipping_address' => 'array',
            'billing_address' => 'array',
            'multibanco_reference' => 'array',
            'promised_ship_on' => 'date',
            'shipping_cost_cents' => 'integer',
            'payment_fee_cents' => 'integer',
            'other_cost_cents' => 'integer',
            'paid_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'stock_issue' => 'boolean',
            'mail_muted' => 'boolean',
            'invoiced_at' => 'datetime',
            'invoice_emailed_at' => 'datetime',
            'attribution_link_id' => 'integer',
            'attribution_source_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<PromoCode, $this> */
    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** Os estados em que um item esta no quadro de producao. */
    public const PRODUCTION_BOARD_STATUSES = ['awaiting_production', 'printing', 'quality_check', 'ready'];

    /**
     * Encomenda com artigos visiveis no quadro de producao: a equipa de
     * Producao so abre os ficheiros aprovados destas. Fora disto so os
     * admins. O criterio e o do quadro (OrderItem::scopeOnProductionBoard).
     */
    public function isOnProductionBoard(): bool
    {
        return $this->items()->onProductionBoard()->exists();
    }

    /** @return HasMany<OrderStatusHistory, $this> */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    /** @return HasMany<ShippingSwitchOffer, $this> */
    public function shippingSwitchOffers(): HasMany
    {
        return $this->hasMany(ShippingSwitchOffer::class);
    }

    /** A proposta de envio por CTT em aberto (so pode haver uma). */
    public function openShippingSwitchOffer(): ?ShippingSwitchOffer
    {
        return $this->shippingSwitchOffers()
            ->where('status', ShippingSwitchOffer::OFFERED)
            ->latest('id')
            ->first();
    }

    /** @return HasMany<StockReservation, $this> */
    public function stockReservations(): HasMany
    {
        return $this->hasMany(StockReservation::class);
    }

    /**
     * O recibo da Etsy de onde esta encomenda veio, se veio de la.
     *
     * @return HasOne<EtsyReceipt, $this>
     */
    public function etsyReceipt(): HasOne
    {
        return $this->hasOne(EtsyReceipt::class);
    }

    /** @return HasOne<OrderQuote, $this> */
    public function approvedQuote(): HasOne
    {
        return $this->hasOne(OrderQuote::class)->whereNotNull('accepted_at')->whereNotNull('converted_at');
    }

    public function isPaid(): bool
    {
        return $this->payment_status === 'paid';
    }

    /**
     * O dinheiro entrou, mesmo que parte ja tenha voltado (um reembolso
     * parcial, um desconto dado depois): a encomenda segue o seu caminho como
     * paga. `isPaid()` continua a ser so o "pago por inteiro".
     */
    public function hasPayment(): bool
    {
        return in_array($this->payment_status, ['paid', 'partially_refunded'], true);
    }

    public function isFromEtsy(): bool
    {
        return $this->sales_channel === 'etsy';
    }

    public function isGuest(): bool
    {
        return $this->user_id === null;
    }
}
