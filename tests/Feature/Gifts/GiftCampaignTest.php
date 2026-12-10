<?php

namespace Tests\Feature\Gifts;

use App\Models\GiftCampaign;
use App\Models\Variant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Qual campanha de brinde esta em vigor: ligada e dentro das datas, com o
 * fim exclusivo.
 */
class GiftCampaignTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_is_the_active_campaign_within_its_dates(): void
    {
        $campaign = GiftCampaign::factory()->running()->create();

        $this->assertTrue(GiftCampaign::current()?->is($campaign));
    }

    public function test_current_ignores_off_future_and_ended_campaigns(): void
    {
        GiftCampaign::factory()->running()->create(['is_active' => false]);
        GiftCampaign::factory()->scheduled()->create();
        GiftCampaign::factory()->ended()->create();

        $this->assertNull(GiftCampaign::current());
    }

    public function test_ends_at_is_exclusive(): void
    {
        $campaign = GiftCampaign::factory()->running()->create();

        Carbon::setTestNow($campaign->ends_at);

        $this->assertNull(GiftCampaign::current());
    }

    public function test_state_labels(): void
    {
        $this->assertSame('running', GiftCampaign::factory()->running()->create()->state());
        $this->assertSame('scheduled', GiftCampaign::factory()->scheduled()->create()->state());
        $this->assertSame('ended', GiftCampaign::factory()->ended()->create()->state());
        $this->assertSame('off', GiftCampaign::factory()->running()->create(['is_active' => false])->state());
    }

    public function test_tiers_come_sorted_by_minimum_with_their_variants(): void
    {
        $variants = Variant::factory()->count(2)->create();
        $campaign = GiftCampaign::factory()->running()
            ->withTier(8000, $variants[1])
            ->withTier(4000, $variants[0])
            ->create();

        $tiers = $campaign->tiers()->with('variants')->get();

        $this->assertSame([4000, 8000], $tiers->pluck('min_cents')->all());
        $this->assertTrue($tiers[0]->variants->first()->is($variants[0]));
    }
}
