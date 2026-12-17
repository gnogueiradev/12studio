<?php

namespace Tests\Feature\Mcp;

use App\Mail\OrderConfirmationMail;
use App\Mail\OrderShippedMail;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Write\Orders\OrderCreateManualTool;
use App\Mcp\Tools\Write\Orders\OrderItemSetProductionStatusTool;
use App\Mcp\Tools\Write\Orders\OrderSetPaymentStatusTool;
use App\Mcp\Tools\Write\Orders\OrderTransitionTool;
use App\Models\McpActivity;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

class OrderWriteToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->admin = User::factory()->admin()->create();
    }

    private function writer(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($this->admin);
    }

    private function stockVariant(int $stock = 5, int $priceCents = 1990): Variant
    {
        $product = Product::factory()->create(['fulfillment_mode' => 'in_stock']);

        return Variant::factory()->create([
            'product_id' => $product->id,
            'stock' => $stock,
            'price_cents' => $priceCents,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function order(Variant $variant, array $overrides = []): array
    {
        return [
            'customer_name' => 'Rita Sousa',
            'email' => 'rita.sousa@example.test',
            'phone' => '912345678',
            'sales_channel' => 'vinted',
            'payment_method' => 'vinted',
            'items' => [['variant_id' => $variant->id, 'qty' => 2]],
            ...$overrides,
        ];
    }

    /**
     * O primeiro passo de marcar como paga: devolve a confirmacao e nada muda.
     *
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     */
    private function ask(string $tool, array $arguments): string
    {
        $token = null;

        $this->writer()->tool($tool, $arguments)
            ->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                $json->whereType('confirmacao', 'string')->has('expira_em')->has('total')->etc();
            });

        $this->assertIsString($token);

        return $token;
    }

    public function test_orders_need_a_write_key(): void
    {
        Passport::actingAs($this->admin, ['mcp:read']);

        StudioServer::actingAs($this->admin)
            ->tool(OrderCreateManualTool::class, $this->order($this->stockVariant()))
            ->assertNotRegistered();
    }

    public function test_a_manual_order_uses_the_catalog_price_and_takes_stock(): void
    {
        $variant = $this->stockVariant(stock: 5, priceCents: 1990);

        $this->writer()->tool(OrderCreateManualTool::class, $this->order($variant))
            ->assertOk()
            ->assertSee('registada')
            // Resposta com contactos mascarados, nunca em claro.
            ->assertSee('r***@example.test')
            ->assertDontSee('rita.sousa@')
            ->assertDontSee('912345678');

        $order = Order::query()->sole();
        $this->assertSame(3980, $order->subtotal_cents);
        $this->assertSame('vinted', $order->sales_channel);
        $this->assertSame($this->admin->id, $order->created_by_user_id);
        $this->assertSame(3, $variant->refresh()->stock);

        // Sem pedir, nao ha email ao cliente.
        Mail::assertNotQueued(OrderConfirmationMail::class);
    }

    public function test_an_address_without_the_optional_lines_is_saved(): void
    {
        // Sem line2 nem telefone: o MCP so traz as chaves que recebeu.
        $arguments = $this->order($this->stockVariant(), ['line1' => 'Rua das Flores 12', 'postal_code' => '4400-123', 'city' => 'Gaia']);
        unset($arguments['phone']);

        $this->writer()->tool(OrderCreateManualTool::class, $arguments)
            ->assertOk()
            ->assertSee('registada');

        $this->assertSame([
            'name' => 'Rita Sousa',
            'line1' => 'Rua das Flores 12',
            'line2' => null,
            'postalCode' => '4400-123',
            'city' => 'Gaia',
            'country' => 'PT',
            'phone' => null,
        ], Order::query()->sole()->shipping_address);
    }

    public function test_the_confirmation_email_is_opt_in(): void
    {
        $this->writer()->tool(OrderCreateManualTool::class, $this->order($this->stockVariant(), ['send_confirmation' => true]))
            ->assertOk()
            ->assertSee('Email de confirmação enviado');

        Mail::assertQueued(OrderConfirmationMail::class);
    }

    public function test_a_different_price_needs_a_reason(): void
    {
        $variant = $this->stockVariant();

        $this->writer()->tool(OrderCreateManualTool::class, $this->order($variant, [
            'items' => [['variant_id' => $variant->id, 'qty' => 1, 'unit_price' => '10']],
        ]))->assertHasErrors()->assertSee('motivo');

        $this->assertSame(0, Order::query()->count());

        $this->writer()->tool(OrderCreateManualTool::class, $this->order($variant, [
            'items' => [['variant_id' => $variant->id, 'qty' => 1, 'unit_price' => '10', 'price_override_reason' => 'Desconto Vinted']],
        ]))->assertOk();

        $this->assertSame(1000, Order::query()->sole()->subtotal_cents);
    }

    public function test_no_stock_means_no_order(): void
    {
        $variant = $this->stockVariant(stock: 1);

        $this->writer()->tool(OrderCreateManualTool::class, $this->order($variant))
            ->assertHasErrors()
            ->assertSee('Sem stock suficiente');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(1, $variant->refresh()->stock);
    }

    public function test_zone_shipping_follows_the_address(): void
    {
        config(['shop.shipping.zones.eu.cents' => 990, 'shop.shipping.zones.world.cents' => null]);

        // Espanha como Portugal: 2 x 19,90 passa o limite dos portes gratis.
        $this->writer()->tool(OrderCreateManualTool::class, $this->order($this->stockVariant(), [
            'shipping_price' => 'zona', 'country' => 'ES', 'postal_code' => '28013', 'line1' => 'Calle Mayor 5', 'city' => 'Madrid',
        ]))->assertOk();
        $this->assertSame(0, Order::query()->latest('id')->first()->shipping_cents);

        $variant = $this->stockVariant(priceCents: 1000);
        $this->writer()->tool(OrderCreateManualTool::class, $this->order($variant, [
            'items' => [['variant_id' => $variant->id, 'qty' => 1]],
            'shipping_price' => 'zona', 'country' => 'PT', 'postal_code' => '4400-123', 'line1' => 'Rua A', 'city' => 'Gaia',
        ]))->assertOk();
        $this->assertSame(450, Order::query()->latest('id')->first()->shipping_cents);

        $this->writer()->tool(OrderCreateManualTool::class, $this->order($this->stockVariant(), [
            'shipping_price' => 'zona', 'country' => 'DE', 'postal_code' => '10115', 'line1' => 'Hauptstr. 1', 'city' => 'Berlin',
        ]))->assertOk();
        $this->assertSame(990, Order::query()->latest('id')->first()->shipping_cents);
    }

    public function test_zone_shipping_without_a_rate_is_refused(): void
    {
        config(['shop.shipping.zones.world.cents' => null]);
        $variant = $this->stockVariant();

        $this->writer()->tool(OrderCreateManualTool::class, $this->order($variant, [
            'shipping_price' => 'zona', 'country' => 'US', 'postal_code' => '10001', 'line1' => '5th Ave', 'city' => 'New York',
        ]))->assertHasErrors()->assertSee('Fora da União Europeia');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(5, $variant->refresh()->stock);
    }

    public function test_the_email_is_required_outside_hand_sales(): void
    {
        $this->writer()->tool(OrderCreateManualTool::class, $this->order($this->stockVariant(), ['email' => null]))
            ->assertHasErrors();
    }

    public function test_paying_moves_the_order_forward(): void
    {
        $variant = $this->stockVariant();
        $this->writer()->tool(OrderCreateManualTool::class, $this->order($variant))->assertOk();
        $order = Order::query()->sole();

        $arguments = ['order_number' => $order->order_number, 'payment_status' => 'paid'];
        $token = $this->ask(OrderSetPaymentStatusTool::class, $arguments);

        $this->writer()->tool(OrderSetPaymentStatusTool::class, [...$arguments, 'confirmacao' => $token])
            ->assertOk();

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        // So artigos em stock: nao ha nada para produzir, segue para expedicao.
        $this->assertSame('ready_to_ship', $order->status);
    }

    public function test_the_confirmation_expiry_is_shown_in_lisbon_time(): void
    {
        // Julho: Lisboa esta em UTC+1.
        $this->travelTo(CarbonImmutable::parse('2026-07-10 09:00', 'UTC'));
        $variant = $this->stockVariant();
        $this->writer()->tool(OrderCreateManualTool::class, $this->order($variant))->assertOk();
        $order = Order::query()->sole();

        $this->writer()->tool(OrderSetPaymentStatusTool::class, ['order_number' => $order->order_number, 'payment_status' => 'paid'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('expira_em', '2026-07-10 10:10')
                ->etc());
    }

    public function test_refunds_and_failures_stay_in_the_backoffice(): void
    {
        $order = Order::factory()->paid()->create();

        $this->writer()->tool(OrderSetPaymentStatusTool::class, ['order_id' => $order->id, 'payment_status' => 'refunded'])
            ->assertHasErrors();

        $this->writer()->tool(OrderTransitionTool::class, ['order_id' => $order->id, 'status' => 'cancelled'])
            ->assertHasErrors();

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('paid', $order->status);
    }

    public function test_an_unpaid_order_only_advances_with_force_and_a_note(): void
    {
        $order = Order::factory()->create(['status' => 'pending_payment', 'payment_status' => 'pending']);

        $this->writer()->tool(OrderTransitionTool::class, ['order_id' => $order->id, 'status' => 'in_production'])
            ->assertHasErrors();

        $this->writer()->tool(OrderTransitionTool::class, ['order_id' => $order->id, 'status' => 'in_production', 'force' => true])
            ->assertHasErrors()
            ->assertSee('nota');

        $this->writer()->tool(OrderTransitionTool::class, [
            'order_id' => $order->id,
            'status' => 'in_production',
            'force' => true,
            'note' => 'Paga em mão amanhã',
        ])->assertOk();

        $this->assertSame('in_production', $order->refresh()->status);
    }

    public function test_shipping_sends_the_shipped_email(): void
    {
        $order = Order::factory()->paid()->create(['status' => 'ready_to_ship', 'email' => 'cliente@example.test']);

        $this->writer()->tool(OrderTransitionTool::class, ['order_id' => $order->id, 'status' => 'shipped'])
            ->assertOk()
            ->assertSee('Email de expedição');

        Mail::assertQueued(OrderShippedMail::class);
        $this->assertNotNull($order->refresh()->shipped_at);
    }

    public function test_a_hand_delivery_marked_shipped_does_not_claim_an_email(): void
    {
        $order = Order::factory()->paid()->create(['status' => 'ready_to_ship', 'email' => 'cliente@example.test', 'delivery_method' => Order::DELIVERY_HAND]);

        $this->writer()->tool(OrderTransitionTool::class, ['order_id' => $order->id, 'status' => 'shipped'])
            ->assertOk()
            ->assertDontSee('Email de expedição');

        Mail::assertNotQueued(OrderShippedMail::class);
    }

    public function test_orders_never_go_backwards(): void
    {
        $order = Order::factory()->paid()->create(['status' => 'shipped']);

        $this->writer()->tool(OrderTransitionTool::class, ['order_id' => $order->id, 'status' => 'in_production'])
            ->assertHasErrors();

        $this->assertSame('shipped', $order->refresh()->status);
    }

    public function test_the_last_ready_item_moves_the_order_to_shipping(): void
    {
        $order = Order::factory()->paid()->create(['status' => 'in_production']);
        $item = OrderItem::factory()->madeToOrder()->create(['order_id' => $order->id, 'production_status' => 'quality_check']);

        $this->writer()->tool(OrderItemSetProductionStatusTool::class, ['item_id' => $item->id, 'production_status' => 'ready'])
            ->assertOk();

        $this->assertSame('ready', $item->refresh()->production_status);
        $this->assertSame('ready_to_ship', $order->refresh()->status);

        $activity = McpActivity::query()->where('tool', 'order_item_set_production_status')->sole();
        $this->assertSame('quality_check', $activity->changes['before']['production_status']);
    }

    public function test_marking_paid_needs_two_steps(): void
    {
        $order = Order::factory()->create(['status' => 'pending_payment', 'payment_status' => 'pending', 'payment_method' => 'cash']);
        $arguments = ['order_id' => $order->id, 'payment_status' => 'paid', 'payment_method' => 'mbway'];

        $token = $this->ask(OrderSetPaymentStatusTool::class, $arguments);

        // O primeiro passo nao muda nada, nem o metodo.
        $order->refresh();
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending_payment', $order->status);
        $this->assertSame('cash', $order->payment_method);

        $this->writer()->tool(OrderSetPaymentStatusTool::class, [...$arguments, 'confirmacao' => $token])->assertOk();
        $this->assertSame('paid', $order->refresh()->payment_status);

        // A confirmacao nao vai para o rasto (nem para o Discord).
        $activity = McpActivity::query()->where('tool', 'order_set_payment_status')->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertArrayNotHasKey('confirmacao', $activity->arguments ?? []);
    }

    public function test_a_paid_confirmation_is_single_use_and_bound_to_the_order(): void
    {
        $order = Order::factory()->create(['status' => 'pending_payment', 'payment_status' => 'pending']);
        $other = Order::factory()->create(['status' => 'pending_payment', 'payment_status' => 'pending']);

        $token = $this->ask(OrderSetPaymentStatusTool::class, ['order_id' => $order->id, 'payment_status' => 'paid']);

        // Noutra encomenda, a mesma confirmacao nao vale — e gasta-se.
        $this->writer()->tool(OrderSetPaymentStatusTool::class, ['order_id' => $other->id, 'payment_status' => 'paid', 'confirmacao' => $token])
            ->assertHasErrors([OrderSetPaymentStatusTool::EXPIRED_MESSAGE]);
        $this->writer()->tool(OrderSetPaymentStatusTool::class, ['order_id' => $order->id, 'payment_status' => 'paid', 'confirmacao' => $token])
            ->assertHasErrors([OrderSetPaymentStatusTool::EXPIRED_MESSAGE]);

        $this->assertSame('pending', $order->refresh()->payment_status);
        $this->assertSame('pending', $other->refresh()->payment_status);
    }

    public function test_a_paid_confirmation_dies_when_the_total_changes(): void
    {
        $order = Order::factory()->create(['status' => 'pending_payment', 'payment_status' => 'pending', 'total_cents' => 2000]);
        $token = $this->ask(OrderSetPaymentStatusTool::class, ['order_id' => $order->id, 'payment_status' => 'paid']);

        $order->update(['total_cents' => 200]);

        $this->writer()->tool(OrderSetPaymentStatusTool::class, ['order_id' => $order->id, 'payment_status' => 'paid', 'confirmacao' => $token])
            ->assertHasErrors([OrderSetPaymentStatusTool::EXPIRED_MESSAGE]);
        $this->assertSame('pending', $order->refresh()->payment_status);
    }

    public function test_an_online_store_order_warns_about_stripe(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending_payment',
            'payment_status' => 'pending',
            'sales_channel' => 'website',
            'stripe_session_id' => 'cs_test_123',
        ]);

        $this->writer()->tool(OrderSetPaymentStatusTool::class, ['order_id' => $order->id, 'payment_status' => 'paid'])
            ->assertOk()
            ->assertSee('Stripe');

        $this->assertSame('pending', $order->refresh()->payment_status);
    }

    public function test_back_to_pending_is_one_call(): void
    {
        $order = Order::factory()->paid()->create();

        $this->writer()->tool(OrderSetPaymentStatusTool::class, ['order_id' => $order->id, 'payment_status' => 'pending'])
            ->assertOk();

        $this->assertSame('pending', $order->refresh()->payment_status);
    }

    public function test_a_manual_order_born_paid_needs_two_steps(): void
    {
        $variant = $this->stockVariant(stock: 5, priceCents: 1990);
        $arguments = $this->order($variant, ['payment_status' => 'paid', 'shipping_price' => '4,50']);

        $token = null;
        $this->writer()->tool(OrderCreateManualTool::class, $arguments)
            ->assertOk()
            ->assertSee('Nada foi registado')
            ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                // 2 x 19,90 + 4,50 de portes.
                $json->where('total.cents', 4430)->has('expira_em')->etc();
            });

        $this->assertIsString($token);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(5, $variant->refresh()->stock);

        // Outra quantidade com a mesma confirmacao: recusa e nada fica.
        $changed = $arguments;
        $changed['items'][0]['qty'] = 1;
        $this->writer()->tool(OrderCreateManualTool::class, [...$changed, 'confirmacao' => $token])
            ->assertHasErrors([OrderSetPaymentStatusTool::EXPIRED_MESSAGE]);
        $this->assertSame(0, Order::query()->count());

        // Um pedido novo, e o segundo passo igual ao primeiro: regista.
        $token = null;
        $this->writer()->tool(OrderCreateManualTool::class, $arguments)
            ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                $json->etc();
            });
        $this->assertIsString($token);

        $this->writer()->tool(OrderCreateManualTool::class, [...$arguments, 'confirmacao' => $token])->assertOk();

        $order = Order::query()->sole();
        $this->assertSame('paid', $order->payment_status);
    }

    public function test_the_audit_masks_the_customer_contacts(): void
    {
        $this->writer()->tool(OrderCreateManualTool::class, $this->order($this->stockVariant()))->assertOk();

        $activity = McpActivity::query()->where('tool', 'order_create_manual')->sole();

        $this->assertSame('r***@example.test', $activity->arguments['email']);
        $this->assertSame('9******78', $activity->arguments['phone']);
    }
}
