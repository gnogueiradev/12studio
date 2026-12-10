<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\GiftCampaignFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Uma campanha de brinde: entre `starts_at` e `ends_at` (fim exclusivo), uma
 * compra na loja online que chegue a um escalao leva o brinde do escalao mais
 * alto. Nao se apaga: desliga-se. Nunca ha duas ligadas com datas
 * sobrepostas (App\Gifts\GiftCampaignService).
 *
 * @property int $id
 * @property string $name
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read int|null $tiers_count
 */
#[Fillable(['name', 'starts_at', 'ends_at', 'is_active'])]
class GiftCampaign extends Model
{
    /** @use HasFactory<GiftCampaignFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<GiftCampaignTier, $this> */
    public function tiers(): HasMany
    {
        return $this->hasMany(GiftCampaignTier::class)->orderBy('min_cents');
    }

    /**
     * Ligadas e dentro das datas no instante dado (agora, por omissao).
     *
     * @param  Builder<static>  $query
     */
    public function scopeInForce(Builder $query, ?CarbonInterface $at = null): void
    {
        $at ??= now();

        $query->where('is_active', true)
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>', $at);
    }

    /** A campanha em vigor agora, se houver. */
    public static function current(): ?self
    {
        return static::query()->inForce()->orderBy('starts_at')->first();
    }

    /** 'off' | 'scheduled' | 'running' | 'ended' */
    public function state(): string
    {
        $now = now();

        return match (true) {
            ! $this->is_active => 'off',
            $now->lt($this->starts_at) => 'scheduled',
            $now->gte($this->ends_at) => 'ended',
            default => 'running',
        };
    }
}
