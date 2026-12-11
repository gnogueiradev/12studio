<?php

namespace App\Models;

use Database\Factories\GiftCampaignTierFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Um degrau de uma campanha de brinde: a partir de `min_cents` (pecas menos o
 * desconto), o cliente leva uma das `variants`. Com uma so, o brinde e fixo.
 *
 * @property int $id
 * @property int $gift_campaign_id
 * @property int $min_cents
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read GiftCampaign $campaign
 */
#[Fillable(['min_cents', 'sort_order'])]
class GiftCampaignTier extends Model
{
    /** @use HasFactory<GiftCampaignTierFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_cents' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<GiftCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(GiftCampaign::class, 'gift_campaign_id');
    }

    /** @return BelongsToMany<Variant, $this> */
    public function variants(): BelongsToMany
    {
        return $this->belongsToMany(Variant::class, 'gift_campaign_tier_variants');
    }
}
