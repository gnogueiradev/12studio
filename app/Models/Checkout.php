<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\CheckoutFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma compra da loja congelada no "Pagar": as linhas com os precos desse
 * momento, quem compra, para onde vai e o total. E nisto que o webhook confia
 * para criar a encomenda — o carrinho pode mudar depois do redirect para o
 * Stripe.
 *
 * Guarda dados pessoais de quem pode nunca chegar a comprar: sem encomenda,
 * sai ao fim de 30 dias (prunable). Com encomenda fica, que e o rasto dela,
 * mas sem os dados pessoais, que passaram para a encomenda.
 *
 * `attribution`: o clique num email que o carrinho trazia no "Pagar", tal e
 * qual; a janela so se ve ao pagar (App\Marketing\Attribution).
 *
 * @property int $id
 * @property int|null $user_id
 * @property string|null $token
 * @property int|null $cart_id
 * @property int|null $order_id
 * @property array<int, array<string, mixed>> $items_snapshot
 * @property array{name: string, email: string, phone: string, nif: string|null, contact_preference?: string|null}|null $customer
 * @property array{name: string, line1: string, line2: string|null, postalCode: string, city: string, country: string, phone: string}|null $shipping_address
 * @property string|null $delivery_method 'post' (CTT) ou 'hand' (em mao); nulo vale correio
 * @property int $subtotal_cents
 * @property int $shipping_cents
 * @property int $discount_cents
 * @property int|null $promo_code_id
 * @property string|null $promo_code
 * @property int $total_cents
 * @property string|null $locale
 * @property bool|null $marketing_opt_out false: marcou a caixa do passo 1; null: nao marcou; true: so nos checkouts antigos (a recusa do passo 3)
 * @property bool|null $newsletter_opt_in true: marcou a caixa do passo 1 (texto v2), inscreve depois de pagar (CheckoutSignup)
 * @property string|null $stripe_session_id
 * @property string $status
 * @property string|null $ip_hash
 * @property string|null $ip_wide_hash
 * @property bool|null $multibanco
 * @property CarbonImmutable|null $payment_failed_at
 * @property array{link_id?: mixed, clicked_at?: mixed}|null $attribution
 * @property array<string, mixed>|null $campaign_origin
 * @property array{fbp?: string|null, fbc?: string|null, user_agent?: string|null}|null $meta_signals
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'user_id', 'token', 'cart_id', 'order_id', 'items_snapshot', 'customer', 'shipping_address',
    'subtotal_cents', 'shipping_cents', 'discount_cents', 'promo_code_id', 'promo_code', 'total_cents',
    'locale', 'marketing_opt_out', 'stripe_session_id', 'status', 'expires_at', 'ip_hash', 'attribution', 'campaign_origin', 'meta_signals',
    'ip_wide_hash', 'multibanco', 'payment_failed_at', 'delivery_method', 'newsletter_opt_in',
])]
class Checkout extends Model
{
    /** @use HasFactory<CheckoutFactory> */
    use HasFactory;

    use Prunable;

    public const STATUSES = ['open', 'completed', 'expired'];

    /** Os dias que fica o retrato de quem nao chegou a comprar. */
    public const PRUNE_DAYS = 30;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'items_snapshot' => 'array',
            'customer' => 'array',
            'shipping_address' => 'array',
            'subtotal_cents' => 'integer',
            'shipping_cents' => 'integer',
            'discount_cents' => 'integer',
            'total_cents' => 'integer',
            'marketing_opt_out' => 'boolean',
            'newsletter_opt_in' => 'boolean',
            'expires_at' => 'datetime',
            'multibanco' => 'boolean',
            'payment_failed_at' => 'datetime',
            'attribution' => 'array',
            'campaign_origin' => 'array',
            'meta_signals' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Sem encomenda e com mais de 30 dias: dados pessoais de quem nao
     * comprou. Um checkout com encomenda nunca sai.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->whereNull('order_id')
            ->where('created_at', '<', now()->subDays(self::PRUNE_DAYS));
    }
}
