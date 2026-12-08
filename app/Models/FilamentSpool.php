<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $material_id
 * @property int $color_id
 * @property string $label
 * @property int $initial_grams
 * @property int $remaining_grams
 */
#[Fillable(['material_id', 'color_id', 'label', 'initial_grams', 'remaining_grams'])]
class FilamentSpool extends Model
{
    /** @return BelongsTo<Material, $this> */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /** @return BelongsTo<Color, $this> */
    public function color(): BelongsTo
    {
        return $this->belongsTo(Color::class);
    }

    /** @return HasMany<ProductionBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(ProductionBatch::class);
    }
}
