<?php

namespace Tests\Feature\Shop;

use App\Models\Product;
use App\Models\Variant;
use App\Services\PricingSettings;
use App\Services\SettingService;
use App\Shop\LeadTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O prazo de quem faz por encomenda: os pratos que a quantidade ocupa,
 * arrumados em dias de capacidade fixa, mais a base do produto e a margem
 * de sempre (+2).
 */
class LeadTimeTest extends TestCase
{
    use RefreshDatabase;

    private function variant(?int $minutes, ?int $perPlate, ?int $baseDays = 1): Variant
    {
        $product = Product::factory()->create([
            'fulfillment_mode' => 'made_to_order',
            'production_time_days' => $baseDays,
        ]);

        return Variant::factory()->for($product)->create([
            'printing_time_minutes' => $minutes,
            'pieces_per_plate' => $perPlate,
        ])->load('product');
    }

    private function lead(): LeadTime
    {
        return app(LeadTime::class);
    }

    public function test_keyrings_ten_pieces_stay_at_one_to_three(): void
    {
        $this->assertSame([1, 3], $this->lead()->forVariant($this->variant(20, 5), 10));
    }

    public function test_sculptures_ten_pieces_take_five_to_seven(): void
    {
        $this->assertSame([5, 7], $this->lead()->forVariant($this->variant(240, 2), 10));
    }

    public function test_one_to_five_pieces_have_the_same_lead(): void
    {
        $variant = $this->variant(110, 5);

        $this->assertSame([1, 3], $this->lead()->forVariant($variant, 1));
        $this->assertSame([1, 3], $this->lead()->forVariant($variant, 5));
        $this->assertSame([2, 4], $this->lead()->forVariant($variant, 6));
    }

    public function test_plate_longer_than_a_day_takes_two_days(): void
    {
        // 14 h por prato com 10 h por dia: cada prato ocupa dois dias, e o
        // segundo comeca num dia novo.
        $this->assertSame([4, 6], $this->lead()->forVariant($this->variant(840, 1), 2));
    }

    public function test_partial_last_plate_counts_only_its_pieces(): void
    {
        // 7 pecas, 5 por prato: um prato de 600 min (enche o dia) e outro de
        // 240 min, que vai para o dia seguinte.
        $this->assertSame([2, 4], $this->lead()->forVariant($this->variant(120, 5), 7));
    }

    public function test_without_plate_data_it_is_todays_lead(): void
    {
        $noPlates = $this->variant(240, null);
        $noMinutes = $this->variant(null, 2);

        $this->assertSame([1, 3], $this->lead()->forVariant($noPlates, 1));
        $this->assertSame([1, 3], $this->lead()->forVariant($noPlates, 20));
        $this->assertSame([1, 3], $this->lead()->forVariant($noMinutes, 1));
        $this->assertSame([1, 3], $this->lead()->forVariant($noMinutes, 20));
    }

    public function test_without_production_days_there_is_no_lead(): void
    {
        $this->assertNull($this->lead()->forVariant($this->variant(240, 2, null), 10));
    }

    public function test_lines_without_data_do_not_add_days(): void
    {
        $sculpture = $this->variant(240, 2);
        $unknown = $this->variant(null, null, 3);

        $this->assertSame([7, 9], $this->lead()->forLines([
            ['variant' => $sculpture, 'qty' => 10],
            ['variant' => $unknown, 'qty' => 4],
        ]));
    }

    public function test_capacity_comes_from_settings(): void
    {
        $sculpture = $this->variant(240, 2);
        $settings = app(SettingService::class);

        $settings->set(PricingSettings::KEY_PRINT_HOURS_PER_DAY, 20);
        $this->assertSame(20, app(PricingSettings::class)->printHoursPerDay());
        $this->assertSame([3, 5], $this->lead()->forVariant($sculpture, 10));

        foreach ([0, 'x', 99] as $bad) {
            $settings->set(PricingSettings::KEY_PRINT_HOURS_PER_DAY, $bad);
            $this->assertSame(10, app(PricingSettings::class)->printHoursPerDay());
            $this->assertSame([5, 7], $this->lead()->forVariant($sculpture, 10));
        }
    }

    public function test_by_quantity_lists_one_entry_per_quantity(): void
    {
        $variant = $this->variant(240, 2);
        $table = $this->lead()->byQuantity($variant, 20);

        $this->assertCount(20, $table);
        $this->assertSame($this->lead()->forVariant($variant, 1), $table[0]);
        $this->assertSame([5, 7], $table[9]);
    }
}
