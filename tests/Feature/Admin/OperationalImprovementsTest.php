<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Support\Micros;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OperationalImprovementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_production_finish_after_the_promise_warns_the_admin_and_costs_are_allocated_per_unit(): void
    {
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00', 'Europe/Lisbon'));
        $this->actingAs(User::factory()->admin()->create());
        $order = Order::factory()->paid()->create(['status' => 'in_production', 'total_cents' => 1000]);
        $first = OrderItem::factory()->madeToOrder()->for($order)->create(['qty' => 1]);
        $other = Order::factory()->paid()->create();
        $second = OrderItem::factory()->madeToOrder()->for($other)->create(['qty' => 2]);

        $this->patch(route('admin.encomendas.operacao', $order), [
            'promised_ship_on' => '2026-12-05',
            'shipping_cost_cents' => 100,
            'payment_fee_cents' => 25,
            'other_cost_cents' => null,
        ])->assertSessionHasNoErrors();

        $batch = ProductionBatch::query()->create([
            'printer_name' => 'Impressora de teste',
            'scheduled_at' => '2026-12-05 23:30:00',
            'estimated_minutes' => 60,
            'machine_micros_per_hour' => Micros::fromCents(101),
        ]);
        $batch->items()->attach([$first->id, $second->id]);

        $this->get(route('admin.encomendas.prazos'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)
                ->where('orders.data.0.state', 'risk'));
        // Em atraso conta-se na BD; enviada ja nao e aviso.
        Order::factory()->paid()->create(['status' => 'in_production', 'promised_ship_on' => '2026-12-01']);
        Order::factory()->paid()->create(['status' => 'shipped', 'promised_ship_on' => '2026-12-01']);
        $this->get(route('admin.dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('deadlineWarnings', 2));
        $this->get(route('admin.encomendas.show', $order))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('operations.margin.estimatedProductionCents', 34)
                ->where('operations.margin.actualProductionCents', null)
                ->where('operations.margin.estimatedBalanceCents', null));

        $batch->update(['completed_at' => now(), 'actual_minutes' => 60]);
        $first->update(['production_status' => 'ready']);
        $second->update(['production_status' => 'ready']);
        $this->patch(route('admin.encomendas.operacao', $order), [
            'promised_ship_on' => '2026-12-05',
            'shipping_cost_cents' => 100,
            'payment_fee_cents' => 25,
            'other_cost_cents' => 0,
        ])->assertSessionHasNoErrors();
        $this->get(route('admin.encomendas.show', $order))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('operations.deadline.state', 'on_track')
                ->where('operations.margin.actualProductionCents', 34)
                ->where('operations.margin.actualBalanceCents', 841));
        $this->get(route('admin.encomendas.show', $other))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('operations.margin.actualProductionCents', 67));
    }

    public function test_batch_dispatch_prints_addresses_and_is_atomic_and_safe_to_retry(): void
    {
        Mail::fake();
        $address = ['line1' => 'Rua <Oficina>', 'postalCode' => '1000-001', 'city' => 'Lisboa', 'country' => 'PT'];
        $ready = ['status' => 'ready_to_ship', 'shipping_address' => $address];
        $order = Order::factory()->paid()->create($ready + ['tracking_number' => 'OLD', 'tracking_url' => 'https://carrier.test/OLD']);
        $another = Order::factory()->paid()->create($ready);
        $unpaid = Order::factory()->create($ready);
        $labels = route('admin.encomendas.expedicao.etiquetas', ['ids' => [$order->id, $another->id]]);
        $dispatch = route('admin.encomendas.expedicao.index');
        $ship = route('admin.encomendas.expedicao.registar');

        $this->actingAs(User::factory()->production()->create())->get($labels)->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get($dispatch)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 2));
        $this->get($labels)->assertOk()->assertSee($order->order_number)
            ->assertSee($another->order_number)->assertSee('Rua <Oficina>')
            ->assertDontSee('Rua <Oficina>', false)->assertSee('1000-001');

        $line = ['id' => $order->id, 'tracking' => 'TRACK-1'];
        $this->post($ship, ['shipments' => [$line, ['id' => $unpaid->id, 'tracking' => 'TRACK-2']]])
            ->assertSessionHasErrors('shipments');
        $this->assertSame('ready_to_ship', $order->refresh()->status);
        $this->assertSame('OLD', $order->tracking_number);
        $this->assertSame(0, $order->statusHistories()->count());

        $payload = ['shipments' => [$line, ['id' => $another->id, 'tracking' => 'TRACK-3']]];
        $this->post($ship, $payload)->assertSessionHasNoErrors();
        $this->post($ship, $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'shipped', 'tracking_number' => 'TRACK-1', 'tracking_url' => null]);
        $this->assertDatabaseHas('orders', ['id' => $another->id, 'status' => 'shipped', 'tracking_number' => 'TRACK-3']);
        $this->assertSame(1, $order->statusHistories()->count());
        $this->get($labels)->assertConflict();
    }

    public function test_invoicing_data_and_references_are_restricted_to_admin_and_orders_with_payment(): void
    {
        $paid = Order::factory()->paid()->create();
        OrderItem::factory()->for($paid)->create(['product_name' => 'Peça A', 'vat_rate' => 23]);
        $pending = Order::factory()->create();
        $export = route('admin.encomendas.dados-faturacao', $paid);
        $reference = [
            'invoice_provider' => 'Registo externo',
            'invoice_number' => 'FT 1/42',
            'invoice_url' => 'https://issuer.test/42',
            'invoiced_on' => today()->toDateString(),
        ];

        $this->get($export)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->production()->create())->get($export)->assertForbidden();
        $this->actingAs(User::factory()->admin()->create());
        $this->get(route('admin.encomendas.dados-faturacao', $pending))->assertConflict();
        $this->patch(route('admin.encomendas.faturacao', $pending), $reference)->assertSessionHasErrors('invoice_number');
        $this->get($export)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="dados-faturacao-'.$paid->id.'.json"')
            ->assertJsonPath('order_reference', $paid->order_number)
            ->assertJsonPath('items.0.product_name', 'Peça A')
            ->assertJsonMissingPath('guest_access_token');
        $this->patch(route('admin.encomendas.faturacao', $paid), $reference)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('orders', ['id' => $paid->id, 'invoice_number' => 'FT 1/42', 'invoice_provider' => 'Registo externo']);
    }
}
