<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $draft_id
 * @property int|null $created_by_user_id
 * @property int|null $order_id
 * @property string $public_id
 * @property array<string, mixed> $snapshot
 * @property string|null $scope
 * @property Carbon|null $promised_ship_on
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $converted_at
 */
#[Fillable(['draft_id', 'created_by_user_id', 'order_id', 'public_id', 'snapshot', 'scope', 'promised_ship_on', 'expires_at', 'accepted_at', 'revoked_at', 'converted_at'])]
class OrderQuote extends Model
{
    /** Dias em que o link continua a abrir depois da validade. */
    public const LINK_GRACE_DAYS = 30;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'promised_ship_on' => 'date',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
            'converted_at' => 'datetime',
        ];
    }

    /** @return BelongsToMany<ConversationAttachment, $this> */
    public function attachments(): BelongsToMany
    {
        return $this->belongsToMany(ConversationAttachment::class, 'order_quote_attachments')->orderBy('conversation_attachments.id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @param Builder<$this> $query */
    public function scopeRetainsAttachments(Builder $query): void
    {
        $query->whereNull('revoked_at')->where(fn (Builder $active) => $active
            ->where(fn (Builder $quote) => $quote->whereNull('converted_at')
                ->where(fn (Builder $valid) => $valid->whereNotNull('accepted_at')->orWhere('expires_at', '>', now())))
            ->orWhereHas('order', fn (Builder $order) => $order->whereIn('status', ['pending_payment', 'paid', 'in_production', 'ready_to_ship'])));
    }

    /**
     * A assinatura do link vive mais do que a validade: depois dela o cliente
     * ainda ve "Validade terminada" ou o orcamento que aprovou, em vez de um
     * 403. Aprovar continua preso ao `expires_at` (OrderQuoteService::accept).
     */
    public function linkExpiresAt(): CarbonInterface
    {
        return $this->expires_at->copy()->addDays(self::LINK_GRACE_DAYS);
    }

    public function status(): string
    {
        return match (true) {
            $this->converted_at !== null => 'converted',
            $this->revoked_at !== null => 'revoked',
            $this->accepted_at !== null => 'accepted',
            $this->expires_at->isPast() => 'expired',
            default => 'pending',
        };
    }
}
