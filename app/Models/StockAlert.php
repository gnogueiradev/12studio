<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um "Avisa-me quando voltar" da montra: o email (normalizado) que quer saber
 * quando a variante volta ao stock. Um por (variante, email).
 *
 * Por avisar (`notified_at` nulo) espera pela reposicao
 * (App\Listeners\TriggerBackInStock, ou o varrimento de
 * App\Automations\BackInStockAutomation); avisado, ja nao volta a servir. Sai 30
 * dias depois de avisado, ou ao fim de 12 meses por avisar.
 *
 * @property int $id
 * @property int $variant_id
 * @property string $email
 * @property string|null $locale
 * @property CarbonImmutable|null $notified_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Variant $variant
 */
#[Fillable(['variant_id', 'email', 'locale', 'notified_at'])]
class StockAlert extends Model
{
    use Prunable;

    /** Dias que um aviso ja servido fica. */
    public const NOTIFIED_RETENTION_DAYS = 30;

    /** Meses que um aviso por servir espera. */
    public const PENDING_RETENTION_MONTHS = 12;

    /** Avisos por servir que um email pode ter ao mesmo tempo. */
    public const MAX_PENDING_PER_EMAIL = 5;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'variant_id' => 'integer',
            'notified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variant::class);
    }

    /**
     * @param  Builder<StockAlert>  $query
     * @return Builder<StockAlert>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('notified_at');
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where(fn (Builder $query) => $query
                ->whereNotNull('notified_at')
                ->where('notified_at', '<', now()->subDays(self::NOTIFIED_RETENTION_DAYS)))
            ->orWhere(fn (Builder $query) => $query
                ->whereNull('notified_at')
                ->where('created_at', '<', now()->subMonths(self::PENDING_RETENTION_MONTHS)));
    }
}
