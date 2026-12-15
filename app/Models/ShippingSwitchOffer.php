<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ShippingSwitchOfferFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A proposta de envio por CTT de uma entrega em mao que nao se combinou: o
 * cliente paga os portes pelo link /portes/{token} e a encomenda segue por
 * correio. Ate la, fica parada a espera dele.
 *
 * @property int $id
 * @property int $order_id
 * @property string $token
 * @property int $amount_cents
 * @property string $status offered | paid | withdrawn
 * @property string|null $stripe_session_id
 * @property string|null $stripe_payment_intent_id
 * @property CarbonImmutable $offered_at
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $withdrawn_at
 * @property CarbonImmutable|null $refunded_at os portes devolvidos por inteiro no Stripe
 */
#[Fillable([
    'order_id', 'token', 'amount_cents', 'status', 'stripe_session_id',
    'stripe_payment_intent_id', 'offered_at', 'paid_at', 'withdrawn_at', 'refunded_at',
])]
class ShippingSwitchOffer extends Model
{
    /** @use HasFactory<ShippingSwitchOfferFactory> */
    use HasFactory;

    public const OFFERED = 'offered';

    public const PAID = 'paid';

    public const WITHDRAWN = 'withdrawn';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'offered_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
            'refunded_at' => 'immutable_datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === self::OFFERED;
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
