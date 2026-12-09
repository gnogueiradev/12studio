<?php

namespace Tests\Feature\Admin;

use App\Models\Color;
use App\Models\FilamentSpool;
use App\Models\Material;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrinterProfile;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Models\Variant;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProductionBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_staff_can_plan_a_compatible_batch_and_record_time_and_filament(): void
    {
        $this->actingAs(User::factory()->production()->create());
        $printer = PrinterProfile::factory()->create(['active' => true]);
        $material = Material::factory()->create(['price_per_kg_cents' => 2000]);
        $color = Color::factory()->create();
        $variant = $this->variant($material, $color);
        $first = $this->item($variant);
        $second = $this->item($variant);
        $different = $this->item($this->variant($material, Color::factory()->create()));

        $this->get(route('admin.producao.lotes.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/producao/lotes')->has('groups', 2));

        $this->post(route('admin.producao.lotes.store'), $this->payload($printer, [$first, $different]))
            ->assertSessionHasErrors('item_ids');
        $this->post(route('admin.producao.lotes.store'), $this->payload($printer, [$first, $second]))
            ->assertRedirect()->assertSessionHasNoErrors();

        $batch = ProductionBatch::query()->sole();
        $this->assertCount(2, $batch->items);
        $this->assertSame(60, $batch->estimated_minutes);
        $this->assertSame(80, $batch->estimated_grams);
        $this->post(route('admin.producao.lotes.store'), $this->payload($printer, [$first]))
            ->assertSessionHasErrors('item_ids');
        $this->post(route('admin.producao.lotes.store'), $this->payload($printer, [$different]))
            ->assertSessionHasErrors('scheduled_at');

        $this->patch(route('admin.producao.lotes.record', $batch), ['minutes' => 65, 'grams' => 95])
            ->assertRedirect()->assertSessionHasNoErrors();

        $batch->refresh();
        $this->assertNotNull($batch->completed_at);
        $this->assertGreaterThan($batch->costCents(60, 80), $batch->costCents(65, 95));

        // O custo e so para admins: o papel Producao e "sem precos".
        $this->get(route('admin.producao.lotes.index'))->assertInertia(fn (Assert $page) => $page
            ->where('recent.data.0.estimatedCostCents', null)->where('recent.data.0.actualCostCents', null));
        $production = auth()->user();
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.producao.lotes.index'))
            ->assertInertia(fn (Assert $page) => $page->where('recent.data.0.actualCostCents', $batch->costCents(65, 95)));
        $this->actingAs($production);
        $this->assertSame('awaiting_production', $first->refresh()->production_status);
        $this->post(route('admin.producao.lotes.store'), $this->payload($printer, [$first]))
            ->assertSessionHasErrors('item_ids');

        $this->delete(route('admin.producao.lotes.destroy', $batch))->assertSessionHasErrors('batch');
        $this->assertDatabaseHas('production_batches', ['id' => $batch->id, 'actual_minutes' => 65]);

        $this->travel(2)->seconds();
        $orders = app(OrderService::class);
        $orders->setItemProductionStatus($first->refresh(), 'quality_check');
        $orders->setItemProductionStatus($first->refresh(), 'printing');
        $this->post(route('admin.producao.lotes.store'), $this->payload($printer, [$first]))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('production_batches', 2);
    }

    public function test_an_unprivileged_account_cannot_plan_and_cancelling_a_plan_releases_its_articles(): void
    {
        $printer = PrinterProfile::factory()->create(['active' => true]);
        $item = $this->item($this->variant(Material::factory()->create(), Color::factory()->create()));
        $payload = $this->payload($printer, [$item]);

        $this->actingAs(User::factory()->create())->post(route('admin.producao.lotes.store'), $payload)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->production()->create())->post(route('admin.producao.lotes.store'), $payload)
            ->assertSessionHasNoErrors();

        $batch = ProductionBatch::query()->sole();
        $this->delete(route('admin.producao.lotes.destroy', $batch))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('production_batch_items', ['order_item_id' => $item->id]);
        $this->post(route('admin.producao.lotes.store'), $payload)->assertSessionHasNoErrors();
    }

    public function test_a_spool_reserves_estimates_and_records_only_the_change_in_actual_consumption(): void
    {
        $material = Material::factory()->create(['active' => true, 'price_per_kg_cents' => 2000]);
        $color = Color::factory()->create();
        $material->colors()->attach($color);
        $variant = $this->variant($material, $color);
        $printer = PrinterProfile::factory()->create(['active' => true]);
        $first = $this->item($variant);
        $second = $this->item($variant);
        $otherColor = $this->item($this->variant($material, Color::factory()->create()));
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.materiais.bobines.store'), [
                'material_id' => $material->id,
                'color_id' => $color->id,
                'label' => 'PLA 1',
                'grams' => 65,
            ])->assertSessionHasNoErrors();

        $spool = FilamentSpool::query()->sole();
        $this->actingAs(User::factory()->production()->create());
        foreach ([$otherColor, $first] as $item) {
            $response = $this->post(route('admin.producao.lotes.store'), [
                ...$this->payload($printer, [$item]),
                'spool_id' => $spool->id,
            ]);
            $item->is($first) ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('spool_id');
        }
        $this->get(route('admin.producao.lotes.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('spools.0.availableGrams', 25)
                ->where('planned.0.spoolLabel', 'PLA 1'));

        $this->post(route('admin.producao.lotes.store'), [
            ...$this->payload($printer, [$second]), 'spool_id' => $spool->id, 'scheduled_at' => '2026-12-10T12:00',
        ])->assertSessionHasErrors('spool_id');

        $batch = ProductionBatch::query()->sole();
        foreach ([55, 55, 45] as $grams) {
            $this->patch(route('admin.producao.lotes.record', $batch), ['minutes' => 25, 'grams' => $grams])
                ->assertSessionHasNoErrors();
            $this->assertSame(65 - $grams, $spool->refresh()->remaining_grams);
        }
        $this->patch(route('admin.producao.lotes.record', $batch), ['minutes' => 25, 'grams' => 66])
            ->assertSessionHasErrors('grams');
        $this->assertSame(20, $spool->refresh()->remaining_grams);
        $this->assertSame(45, $batch->refresh()->actual_grams);
    }

    private function variant(Material $material, Color $color): Variant
    {
        return Variant::factory()->create([
            'material_id' => $material->id,
            'color_id' => $color->id,
            'printing_time_minutes' => 15,
            'filament_weight_grams' => 20,
        ]);
    }

    private function item(Variant $variant): OrderItem
    {
        return OrderItem::factory()->madeToOrder()
            ->for(Order::factory()->paid()->state(['status' => 'in_production']))
            ->for($variant)->create(['qty' => 2]);
    }

    /** @param  list<OrderItem>  $items */
    private function payload(PrinterProfile $printer, array $items): array
    {
        return [
            'printer_id' => $printer->id,
            'item_ids' => array_map(fn (OrderItem $item) => $item->id, $items),
            'scheduled_at' => '2026-12-10T10:00',
        ];
    }
}
