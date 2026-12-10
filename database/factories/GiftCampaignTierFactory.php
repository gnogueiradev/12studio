<?php

namespace Database\Factories;

use App\Models\GiftCampaign;
use App\Models\GiftCampaignTier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GiftCampaignTier>
 */
class GiftCampaignTierFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'gift_campaign_id' => GiftCampaign::factory(),
            'min_cents' => 4000,
            'sort_order' => 0,
        ];
    }
}
