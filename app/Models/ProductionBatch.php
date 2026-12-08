<?php

namespace App\Models;

use App\Support\Micros;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $printer_profile_id
 * @property int|null $filament_spool_id
 * @property string $printer_name
 * @property string|null $material_name
 * @property string|null $color_name
 * @property int $machine_micros_per_hour
 * @property int|null $material_cents_per_kg
 * @property Carbon $scheduled_at
 * @property Carbon|null $completed_at
 * @property int|null $estimated_minutes
 * @property int|null $estimated_grams
 * @property int|null $actual_minutes
 * @property int|null $actual_grams
 */
#[Fillable([
    'printer_profile_id', 'filament_spool_id', 'printer_name', 'material_name', 'color_name',
    'machine_micros_per_hour', 'material_cents_per_kg', 'scheduled_at',
    'estimated_minutes', 'estimated_grams', 'actual_minutes', 'actual_grams', 'completed_at',
])]
class ProductionBatch extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'completed_at' => 'datetime',
            'machine_micros_per_hour' => 'integer',
            'material_cents_per_kg' => 'integer',
            'estimated_minutes' => 'integer',
            'estimated_grams' => 'integer',
            'actual_minutes' => 'integer',
            'actual_grams' => 'integer',
        ];
    }

    /** @return BelongsTo<FilamentSpool, $this> */
    public function filamentSpool(): BelongsTo
    {
        return $this->belongsTo(FilamentSpool::class);
    }

    /** @return BelongsToMany<OrderItem, $this> */
    public function items(): BelongsToMany
    {
        return $this->belongsToMany(OrderItem::class, 'production_batch_items');
    }

    public function costCents(?int $minutes, ?int $grams): ?int
    {
        if ($minutes === null || ($this->material_cents_per_kg !== null && $grams === null)) {
            return null;
        }

        $machineMicros = Micros::divRound($this->machine_micros_per_hour * $minutes, 60);
        $filamentMicros = Micros::divRound(($this->material_cents_per_kg ?? 0) * ($grams ?? 0) * Micros::PER_CENT, 1000);

        return Micros::divRound($machineMicros + $filamentMicros, Micros::PER_CENT);
    }
}
