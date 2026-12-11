<?php

namespace Tests\Feature\Admin;

use App\Models\GiftCampaign;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A pagina "Brindes" do backoffice: listar, criar e editar campanhas de
 * brinde, com as regras do SaveGiftCampaignRequest.
 */
class GiftCampaignControllerTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return [
            'name' => 'Lançamento',
            // O datetime-local do browser manda o "T".
            'starts_at' => '2027-01-10T00:00',
            'ends_at' => '2027-01-31T23:59',
            'is_active' => false,
            'tiers' => [
                ['min' => '40,00', 'variant_ids' => [Variant::factory()->create()->id]],
                ['min' => '80,00', 'variant_ids' => [Variant::factory()->create()->id, Variant::factory()->create()->id]],
            ],
            ...$overrides,
        ];
    }

    public function test_owner_creates_campaign(): void
    {
        $response = $this->actingAs($this->admin())->post(route('admin.brindes.store'), $this->form());

        $campaign = GiftCampaign::query()->sole();
        $response->assertRedirect(route('admin.brindes.edit', $campaign));
        $this->assertSame([4000, 8000], $campaign->tiers()->pluck('min_cents')->all());
        $this->assertSame(2, $campaign->tiers()->firstWhere('min_cents', 8000)->variants()->count());
    }

    public function test_update_replaces_tiers(): void
    {
        $this->actingAs($this->admin())->post(route('admin.brindes.store'), $this->form());
        $campaign = GiftCampaign::query()->sole();

        $this->patch(route('admin.brindes.update', $campaign), $this->form([
            'name' => 'Natal',
            'tiers' => [['min' => '25', 'variant_ids' => [Variant::factory()->create()->id]]],
        ]))->assertRedirect(route('admin.brindes.edit', $campaign));

        $this->assertSame('Natal', $campaign->refresh()->name);
        $this->assertSame([2500], $campaign->tiers()->pluck('min_cents')->all());
    }

    public function test_overlap_error_is_shown(): void
    {
        GiftCampaign::factory()->create(['name' => 'Natal', 'starts_at' => '2027-01-20 00:00:00', 'ends_at' => '2027-02-20 00:00:00', 'is_active' => true]);

        $this->actingAs($this->admin())
            ->from(route('admin.brindes.create'))
            ->post(route('admin.brindes.store'), $this->form(['is_active' => true]))
            ->assertSessionHasErrors(['is_active' => 'As datas sobrepõem-se à campanha «Natal», que está ligada. Desliga-a ou muda as datas.']);

        $this->assertSame(1, GiftCampaign::query()->count());
    }

    public function test_index_lists_state_and_delivered(): void
    {
        $campaign = GiftCampaign::factory()->running()->withTier(4000, Variant::factory()->create())->create(['name' => 'Lançamento']);
        OrderItem::factory()->for(Order::factory()->paid())->create(['gift_campaign_id' => $campaign->id]);
        OrderItem::factory()->for(Order::factory())->create(['gift_campaign_id' => $campaign->id]);

        $this->actingAs($this->admin())->get(route('admin.brindes.index'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/brindes/index')
            ->has('campaigns', 1)
            ->where('campaigns.0.name', 'Lançamento')
            ->where('campaigns.0.state', 'running')
            ->where('campaigns.0.tiers', 1)
            ->where('campaigns.0.delivered', 1));
    }

    public function test_edit_shows_tiers_in_euros_and_lisbon_time(): void
    {
        $variant = Variant::factory()->create();
        $campaign = GiftCampaign::factory()->withTier(4000, $variant)->create([
            'starts_at' => '2027-07-01 08:00:00',
            'ends_at' => '2027-07-02 08:00:00',
        ]);

        $this->actingAs($this->admin())->get(route('admin.brindes.edit', $campaign))->assertInertia(fn (Assert $page) => $page
            ->component('admin/brindes/edit')
            ->where('campaign.startsAt', '2027-07-01T09:00')
            ->where('campaign.tiers.0.min', '40,00')
            ->where('campaign.tiers.0.variantIds', [$variant->id])
            ->has('variantOptions'));
    }

    public function test_edit_warns_about_unavailable_variants(): void
    {
        $hidden = Variant::factory()->for(Product::factory()->state(['status' => 'draft']))->create();
        $campaign = GiftCampaign::factory()->withTier(4000, $hidden)->create();

        $this->actingAs($this->admin())->get(route('admin.brindes.edit', $campaign))->assertInertia(fn (Assert $page) => $page
            ->has('unavailable', 1)
            ->where('unavailable.0.variant_id', $hidden->id));
    }

    public function test_access_matches_promo_codes(): void
    {
        $this->get(route('admin.brindes.index'))->assertRedirect();

        $production = User::factory()->production()->create();
        $codes = $this->actingAs($production)->get(route('admin.codigos.index'))->getStatusCode();
        $gifts = $this->actingAs($production)->get(route('admin.brindes.index'))->getStatusCode();

        $this->assertSame($codes, $gifts);
        $this->assertNotSame(200, $gifts);

        $this->actingAs($production)->post(route('admin.brindes.store'), $this->form())->assertStatus($codes);
        $this->assertSame(0, GiftCampaign::query()->count());
    }
}
