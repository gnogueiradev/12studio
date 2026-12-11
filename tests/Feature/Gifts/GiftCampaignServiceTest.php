<?php

namespace Tests\Feature\Gifts;

use App\Gifts\GiftCampaignService;
use App\Http\Requests\GiftCampaign\SaveGiftCampaignRequest;
use App\Mcp\FormRequestRunner;
use App\Models\GiftCampaign;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Shop\Buyable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Guardar e ligar campanhas de brinde: as mesmas regras para o backoffice e
 * para o MCP (pelo FormRequestRunner).
 */
class GiftCampaignServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input, ?GiftCampaign $campaign = null): array
    {
        return app(FormRequestRunner::class)->validate(
            SaveGiftCampaignRequest::class,
            $input,
            $this->owner,
            ['giftCampaign' => $campaign],
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        $a = Variant::factory()->create();
        $b = Variant::factory()->create();

        return [
            'name' => 'Lançamento',
            'starts_at' => '2027-01-10 00:00',
            'ends_at' => '2027-01-31 23:59',
            'is_active' => false,
            'tiers' => [
                ['min' => '80,00', 'variant_ids' => [$b->id]],
                ['min' => '40,00', 'variant_ids' => [$a->id]],
            ],
            ...$overrides,
        ];
    }

    private function service(): GiftCampaignService
    {
        return app(GiftCampaignService::class);
    }

    private function assertInvalid(string $field, string $message, callable $call): void
    {
        try {
            $call();
            $this->fail("Esperava um erro em {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
            $this->assertStringContainsString($message, $exception->errors()[$field][0]);
        }
    }

    public function test_save_creates_campaign_with_tiers_sorted_by_min(): void
    {
        $campaign = $this->service()->save($this->validate($this->input()));

        $this->assertSame('Lançamento', $campaign->name);
        $this->assertSame([4000, 8000], $campaign->tiers()->pluck('min_cents')->all());
        $this->assertSame([0, 1], $campaign->tiers()->pluck('sort_order')->all());
    }

    public function test_save_replaces_tiers(): void
    {
        $campaign = $this->service()->save($this->validate($this->input()));
        $variant = Variant::factory()->create();

        $this->service()->save($this->validate($this->input([
            'tiers' => [['min' => '25', 'variant_ids' => [$variant->id]]],
        ]), $campaign), $campaign);

        $this->assertSame([2500], $campaign->tiers()->pluck('min_cents')->all());
        $this->assertSame(1, GiftCampaign::query()->count());
        $this->assertDatabaseCount('gift_campaign_tiers', 1);
        $this->assertDatabaseCount('gift_campaign_tier_variants', 1);
    }

    public function test_dates_are_read_in_lisbon_time(): void
    {
        // Em julho Lisboa esta em UTC+1: meia-noite de Lisboa e 23:00 UTC.
        $campaign = $this->service()->save($this->validate($this->input([
            'starts_at' => '2027-07-01 00:00',
            'ends_at' => '2027-07-02 00:00',
        ])));

        $this->assertSame('2027-06-30 23:00', $campaign->starts_at->utc()->format('Y-m-d H:i'));
    }

    public function test_end_must_be_after_start(): void
    {
        $this->assertInvalid('ends_at', 'depois do início', fn () => $this->validate($this->input([
            'starts_at' => '2027-01-10 00:00',
            'ends_at' => '2027-01-09 00:00',
        ])));
    }

    public function test_duplicate_minimums_are_refused(): void
    {
        $variant = Variant::factory()->create();

        $this->assertInvalid('tiers', 'mínimo', fn () => $this->validate($this->input([
            'tiers' => [
                ['min' => '40', 'variant_ids' => [$variant->id]],
                ['min' => '40,00', 'variant_ids' => [$variant->id]],
            ],
        ])));
    }

    public function test_overlap_with_active_campaign_is_refused(): void
    {
        GiftCampaign::factory()->create([
            'name' => 'Natal',
            'starts_at' => '2027-01-20 00:00:00',
            'ends_at' => '2027-02-20 00:00:00',
            'is_active' => true,
        ]);

        $this->assertInvalid(
            'is_active',
            'As datas sobrepõem-se à campanha «Natal», que está ligada. Desliga-a ou muda as datas.',
            fn () => $this->validate($this->input(['is_active' => true])),
        );
    }

    public function test_overlap_allowed_when_saving_switched_off(): void
    {
        GiftCampaign::factory()->create([
            'starts_at' => '2027-01-20 00:00:00',
            'ends_at' => '2027-02-20 00:00:00',
            'is_active' => true,
        ]);

        $campaign = $this->service()->save($this->validate($this->input(['is_active' => false])));

        $this->assertFalse($campaign->is_active);
    }

    public function test_campaign_does_not_overlap_with_itself(): void
    {
        $campaign = $this->service()->save($this->validate($this->input(['is_active' => true])));

        $this->service()->save($this->validate($this->input(['is_active' => true, 'name' => 'Outro nome']), $campaign), $campaign);

        $this->assertSame('Outro nome', $campaign->refresh()->name);
    }

    public function test_set_active_refuses_overlap(): void
    {
        GiftCampaign::factory()->create(['name' => 'Natal', 'starts_at' => '2027-01-20 00:00:00', 'ends_at' => '2027-02-20 00:00:00', 'is_active' => true]);
        $campaign = $this->service()->save($this->validate($this->input()));

        $this->assertInvalid('is_active', '«Natal»', fn () => $this->service()->setActive($campaign, true));
        $this->assertFalse($campaign->refresh()->is_active);
    }

    public function test_archived_variant_is_refused(): void
    {
        $variant = Variant::factory()->create(['active' => false]);

        $this->assertInvalid('tiers.0.variant_ids.0', 'arquivada', fn () => $this->validate($this->input([
            'tiers' => [['min' => '40', 'variant_ids' => [$variant->id]]],
        ])));
    }

    public function test_variant_of_deleted_product_is_refused(): void
    {
        // product_delete: o produto sai das listas, mas a relacao da variante
        // continua a encontra-lo (withTrashed).
        $variant = Variant::factory()->create();
        $variant->product->delete();

        $this->assertInvalid('tiers.0.variant_ids.0', 'não existe', fn () => $this->validate($this->input([
            'tiers' => [['min' => '40', 'variant_ids' => [$variant->id]]],
        ])));
    }

    public function test_unknown_variant_is_refused(): void
    {
        $this->assertInvalid('tiers.0.variant_ids.0', 'não existe', fn () => $this->validate($this->input([
            'tiers' => [['min' => '40', 'variant_ids' => [999999]]],
        ])));
    }

    public function test_minimum_must_be_a_plain_amount(): void
    {
        // O `numeric` aceita expoentes que o Money le de outra maneira:
        // "99999999999999999e-15" passava como 100 € e gravava um minimo negativo.
        $variant = Variant::factory()->create();

        foreach (['1e2', '99999999999999999e-15', '-5', '12.345', ' 0x10'] as $min) {
            $this->assertInvalid('tiers.0.min', '', fn () => $this->validate($this->input([
                'tiers' => [['min' => $min, 'variant_ids' => [$variant->id]]],
            ])));
        }

        $campaign = $this->service()->save($this->validate($this->input([
            'tiers' => [['min' => '1234,5', 'variant_ids' => [$variant->id]]],
        ])));
        $this->assertSame(123450, $campaign->tiers()->value('min_cents'));
    }

    public function test_an_array_where_a_variant_id_goes_is_refused_not_a_crash(): void
    {
        // (int) ['x'] e 1: com a variante 1 arquivada, a mensagem metia o array numa string.
        $input = $this->input(['tiers' => [['min' => '40', 'variant_ids' => [['x']]]]]);
        Variant::query()->whereKey(1)->update(['active' => false]);

        $this->assertInvalid('tiers.0.variant_ids.0', '', fn () => $this->validate($input));
    }

    public function test_too_many_variants_are_refused_without_looking_each_one_up(): void
    {
        DB::enableQueryLog();

        $this->assertInvalid('tiers.0.variant_ids', '', fn () => $this->validate($this->input([
            'tiers' => [['min' => '40', 'variant_ids' => range(1, 500)]],
        ])));

        $this->assertLessThan(50, count(DB::getQueryLog()));
    }

    public function test_unavailable_lists_hidden_or_sold_out_variants(): void
    {
        $hidden = Variant::factory()->for(Product::factory()->state(['status' => 'draft']))->create();
        $soldOut = Variant::factory()->stock(0)->create();
        $fine = Variant::factory()->create();

        $campaign = GiftCampaign::factory()->withTier(4000, $hidden, $soldOut, $fine)->create();

        $unavailable = collect($this->service()->unavailable($campaign))->keyBy('variant_id');

        $this->assertSame([$hidden->id, $soldOut->id], $unavailable->keys()->sort()->values()->all());
        $this->assertSame(Buyable::NOT_FOR_SALE, $unavailable[$hidden->id]['reason']);
        $this->assertSame(Buyable::SOLD_OUT, $unavailable[$soldOut->id]['reason']);
        $this->assertSame(4000, $unavailable[$hidden->id]['tier_min_cents']);
    }

    public function test_delivered_count_ignores_unpaid_and_cancelled(): void
    {
        $campaign = GiftCampaign::factory()->create();

        foreach ([
            Order::factory()->paid()->create(),
            Order::factory()->create(),
            Order::factory()->create(['status' => 'cancelled', 'payment_status' => 'paid']),
        ] as $order) {
            OrderItem::factory()->for($order)->create(['gift_campaign_id' => $campaign->id]);
        }

        OrderItem::factory()->for(Order::factory()->paid())->create();

        $this->assertSame(1, $this->service()->deliveredCount($campaign));
    }
}
