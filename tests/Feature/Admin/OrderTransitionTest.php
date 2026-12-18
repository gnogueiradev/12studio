<?php

namespace Tests\Feature\Admin;

use App\Mail\OrderShippedMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Variant;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrderTransitionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_a_mixed_order_only_ships_when_the_printed_item_is_ready(): void
    {
        $order = Order::factory()->create();
        OrderItem::factory()->create(['order_id' => $order->id]);
        $printed = OrderItem::factory()->madeToOrder()->create(['order_id' => $order->id]);

        $orders = app(OrderService::class);
        $orders->setPaymentStatus($order, 'paid', $this->admin);

        $this->assertSame('in_production', $order->refresh()->status);

        $orders->setItemProductionStatus($printed, 'printing', $this->admin);
        $this->assertSame('in_production', $order->refresh()->status);

        $orders->setItemProductionStatus($printed->refresh(), 'quality_check', $this->admin);
        $this->assertSame('in_production', $order->refresh()->status);

        $orders->setItemProductionStatus($printed->refresh(), 'ready', $this->admin);
        $this->assertSame('ready_to_ship', $order->refresh()->status);
    }

    public function test_delivering_by_hand_stamps_shipped_at(): void
    {
        $order = Order::factory()->paid()->create([
            'status' => 'ready_to_ship',
            'delivery_method' => Order::DELIVERY_HAND,
            'contact_preference' => 'email',
        ]);
        OrderItem::factory()->create(['order_id' => $order->id]);

        app(OrderService::class)->transitionOrder($order, 'delivered', $this->admin);

        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertNotNull($order->delivered_at);
        $this->assertTrue($order->shipped_at->equalTo($order->delivered_at));
    }

    public function test_delivering_a_posted_order_does_not_stamp_shipped_at(): void
    {
        $order = Order::factory()->paid()->create(['status' => 'ready_to_ship']);
        OrderItem::factory()->create(['order_id' => $order->id]);

        app(OrderService::class)->transitionOrder($order, 'delivered', $this->admin);

        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertNull($order->shipped_at);
    }

    public function test_a_hand_delivery_marked_shipped_sends_no_shipped_mail(): void
    {
        $order = Order::factory()->paid()->create([
            'status' => 'ready_to_ship',
            'delivery_method' => Order::DELIVERY_HAND,
            'contact_preference' => 'phone',
        ]);
        OrderItem::factory()->create(['order_id' => $order->id]);

        app(OrderService::class)->transitionOrder($order, 'shipped', $this->admin);

        Mail::assertNotQueued(OrderShippedMail::class);
        Mail::assertNotSent(OrderShippedMail::class);
    }

    public function test_shipping_sends_the_email_and_stamps_the_date(): void
    {
        $order = Order::factory()->paid()->create();
        OrderItem::factory()->create(['order_id' => $order->id]);

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.estado', $order), [
                'status' => 'shipped',
                'note' => 'Entregue nos CTT.',
            ])
            ->assertRedirect();

        $order->refresh();
        $this->assertSame('shipped', $order->status);
        $this->assertNotNull($order->shipped_at);

        Mail::assertQueued(OrderShippedMail::class);
    }

    /**
     * O número de seguimento escreve-se no mesmo passo em que se marca
     * "Enviada": grava-se antes de o aviso sair, e o aviso leva-o.
     */
    public function test_shipping_saves_the_tracking_before_the_email_goes(): void
    {
        $order = Order::factory()->paid()->create(['status' => 'ready_to_ship']);
        OrderItem::factory()->create(['order_id' => $order->id]);

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.estado', $order), [
                'status' => 'shipped',
                'tracking_number' => 'RR123456789PT',
                'tracking_url' => 'https://www.ctt.pt/feapl_2/app/open/objectSearch/objectSearch.jspx?objects=RR123456789PT',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $order->refresh();
        $this->assertSame('shipped', $order->status);
        $this->assertSame('RR123456789PT', $order->tracking_number);
        $this->assertStringContainsString('RR123456789PT', (string) $order->tracking_url);

        Mail::assertQueued(OrderShippedMail::class, fn (OrderShippedMail $mail): bool => $mail->order->tracking_number === 'RR123456789PT');
    }

    public function test_shipping_without_tracking_fields_keeps_what_was_saved(): void
    {
        $order = Order::factory()->paid()->create([
            'status' => 'ready_to_ship',
            'tracking_number' => 'RR000000001PT',
            'tracking_url' => 'https://ctt.pt/track/RR000000001PT',
        ]);
        OrderItem::factory()->create(['order_id' => $order->id]);

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.estado', $order), ['status' => 'shipped'])
            ->assertRedirect();

        $order->refresh();
        $this->assertSame('shipped', $order->status);
        $this->assertSame('RR000000001PT', $order->tracking_number);
        $this->assertSame('https://ctt.pt/track/RR000000001PT', $order->tracking_url);
    }

    public function test_a_refused_shipment_does_not_keep_the_tracking(): void
    {
        // Por pagar e sem "forçar": o estado não muda, e o número também não
        // fica — senão ficava um seguimento numa encomenda que não seguiu.
        $order = Order::factory()->create();
        OrderItem::factory()->create(['order_id' => $order->id]);

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.estado', $order), [
                'status' => 'shipped',
                'tracking_number' => 'RR123456789PT',
            ])
            ->assertRedirect();

        $order->refresh();
        $this->assertSame('pending_payment', $order->status);
        $this->assertNull($order->tracking_number);
    }

    public function test_tracking_only_rides_along_with_shipped(): void
    {
        $order = Order::factory()->paid()->create(['status' => 'in_production']);
        OrderItem::factory()->create(['order_id' => $order->id]);

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.estado', $order), [
                'status' => 'ready_to_ship',
                'tracking_number' => 'RR123456789PT',
            ])
            ->assertRedirect();

        $order->refresh();
        $this->assertSame('ready_to_ship', $order->status);
        $this->assertNull($order->tracking_number);
    }

    public function test_the_tracking_link_on_shipping_only_takes_web_addresses(): void
    {
        $order = Order::factory()->paid()->create(['status' => 'ready_to_ship']);

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.estado', $order), [
                'status' => 'shipped',
                'tracking_url' => 'javascript://ctt.pt/%0aalert(1)',
            ])
            ->assertSessionHasErrors('tracking_url');

        $this->assertSame('ready_to_ship', $order->refresh()->status);
    }

    public function test_cancelling_returns_stock_to_the_shelf(): void
    {
        $variant = Variant::factory()->stock(3)->create([
            'product_id' => Product::factory()->create()->id,
        ]);
        $order = Order::factory()->create();
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'variant_id' => $variant->id,
            'qty' => 2,
            'fulfillment_mode' => 'in_stock',
        ]);

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.estado', $order), [
                'status' => 'cancelled',
                'note' => 'Cliente desistiu.',
            ]);

        $this->assertSame(5, $variant->refresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'variant_id' => $variant->id,
            'delta' => 2,
            'reason' => 'restock_cancel',
        ]);
    }

    public function test_a_full_refund_before_shipping_returns_stock_to_the_shelf(): void
    {
        [$variant, $order] = $this->paidOrderTaking(2, from: 5);

        app(OrderService::class)->setPaymentStatus($order, 'refunded', null, 'Reembolsada no Stripe.');

        $this->assertSame('refunded', $order->refresh()->status);
        $this->assertSame(5, $variant->refresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'variant_id' => $variant->id,
            'delta' => 2,
            'reason' => 'restock_cancel',
            'order_id' => $order->id,
            'note' => 'Encomenda reembolsada antes do envio.',
        ]);
    }

    public function test_pieces_that_left_the_shop_do_not_come_back_on_their_own(): void
    {
        $service = app(OrderService::class);
        [$shippedVariant, $shipped] = $this->paidOrderTaking(1, from: 3);
        [$deliveredVariant, $delivered] = $this->paidOrderTaking(1, from: 3);
        $service->transitionOrder($shipped, 'shipped', $this->admin);
        $service->transitionOrder($delivered, 'shipped', $this->admin);
        $service->transitionOrder($delivered->refresh(), 'delivered', $this->admin);

        $service->setPaymentStatus($shipped->refresh(), 'refunded', null, 'Reembolsada no Stripe.');
        $service->transitionOrder($delivered->refresh(), 'cancelled', $this->admin, 'Devolvida.');

        $this->assertSame('refunded', $shipped->refresh()->status);
        $this->assertSame('cancelled', $delivered->refresh()->status);
        $this->assertSame(2, $shippedVariant->refresh()->stock);
        $this->assertSame(2, $deliveredVariant->refresh()->stock);
        $this->assertDatabaseMissing('stock_movements', ['reason' => 'restock_cancel']);
    }

    public function test_a_refund_after_a_cancellation_leaves_the_stock_as_the_cancellation_left_it(): void
    {
        $service = app(OrderService::class);

        // Enviada, devolvida como cancelada (as pecas ficaram com o cliente) e
        // so depois reembolsada no Stripe: nada volta a prateleira.
        [$returnedVariant, $returned] = $this->paidOrderTaking(1, from: 3);
        $service->transitionOrder($returned, 'shipped', $this->admin);
        $service->transitionOrder($returned->refresh(), 'cancelled', $this->admin, 'Devolvida.');
        $service->setPaymentStatus($returned->refresh(), 'refunded', null, 'Reembolsada no Stripe.');

        // Cancelada antes do envio (o stock voltou ai) e depois reembolsada:
        // volta uma vez, nao duas.
        [$keptVariant, $kept] = $this->paidOrderTaking(2, from: 5);
        $service->transitionOrder($kept, 'cancelled', $this->admin, 'O cliente desistiu.');
        $service->setPaymentStatus($kept->refresh(), 'refunded', null, 'Reembolsada no Stripe.');

        $this->assertSame('refunded', $returned->refresh()->status);
        $this->assertSame('refunded', $kept->refresh()->status);
        $this->assertSame(2, $returnedVariant->refresh()->stock);
        $this->assertSame(5, $keptVariant->refresh()->stock);
        $this->assertDatabaseMissing('stock_movements', ['order_id' => $returned->id, 'reason' => 'restock_cancel']);
    }

    /**
     * Uma encomenda paga, ja com as pecas tiradas do stock (o movimento da
     * venda ligado a encomenda, como a loja o grava).
     *
     * @return array{0: Variant, 1: Order}
     */
    private function paidOrderTaking(int $qty, int $from): array
    {
        $variant = Variant::factory()->stock($from - $qty)->create([
            'product_id' => Product::factory()->create()->id,
        ]);
        $order = Order::factory()->paid()->create(['status' => 'ready_to_ship']);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'variant_id' => $variant->id,
            'qty' => $qty,
            'fulfillment_mode' => 'in_stock',
        ]);
        StockMovement::query()->create([
            'variant_id' => $variant->id,
            'delta' => -$qty,
            'reason' => 'sale',
            'order_id' => $order->id,
        ]);

        return [$variant, $order];
    }

    public function test_a_partially_refunded_order_keeps_moving_like_a_paid_one(): void
    {
        // Um desconto devolvido depois no Stripe: o dinheiro entrou, a
        // encomenda segue para producao e expedicao sem avanco forcado.
        $order = Order::factory()->paid()->create(['payment_status' => 'partially_refunded']);
        $service = app(OrderService::class);

        $service->transitionOrder($order, 'ready_to_ship', $this->admin);
        $service->transitionOrder($order->refresh(), 'shipped', $this->admin);

        $this->assertSame('shipped', $order->refresh()->status);
        $this->assertSame('partially_refunded', $order->payment_status);
    }

    public function test_advancing_an_unpaid_order_without_force_is_rejected(): void
    {
        $order = Order::factory()->create();
        OrderItem::factory()->create(['order_id' => $order->id]);

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.estado', $order), [
                'status' => 'shipped',
            ])
            ->assertRedirect();

        $this->assertSame('pending_payment', $order->refresh()->status);
    }

    /**
     * O bug do "Avançar estado": depois de um primeiro avanço, o formulário
     * ficava com o estado escolhido antes — que já era o atual — e voltar a
     * carregar em Aplicar pedia o estado em que a encomenda já estava. O
     * service trata isso como no-op, e o controller respondia "Estado
     * atualizado." sem nada ter mudado.
     */
    public function test_asking_for_the_status_the_order_already_has_is_not_reported_as_a_change(): void
    {
        $order = Order::factory()->paid()->create();
        $histories = $order->statusHistories()->count();

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.estado', $order), ['status' => 'paid'])
            ->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        $this->assertSame('paid', $order->refresh()->status);
        $this->assertSame($histories, $order->statusHistories()->count());
    }

    /**
     * "Pagamento confirmado" e o degrau que o pagamento pisa — nao um sitio
     * para onde se empurra a encomenda a mao. Forcado com o pagamento
     * pendente, deixava a encomenda num estado que o advanceAfterPayment ja
     * nao reconhecia: quando o dinheiro chegava, nunca ia para producao.
     */
    public function test_forcing_an_unpaid_order_into_payment_confirmed_is_rejected(): void
    {
        $order = Order::factory()->create();
        OrderItem::factory()->madeToOrder()->create(['order_id' => $order->id]);

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.estado', $order), [
                'status' => 'paid',
                'note' => 'Diz que ja transferiu.',
                'force' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        $this->assertSame('pending_payment', $order->refresh()->status);
    }

    public function test_payment_confirmed_is_not_offered_as_a_manual_step(): void
    {
        $order = Order::factory()->create();

        $this->actingAs($this->admin)
            ->get(route('admin.encomendas.show', $order))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.availableStatuses', [
                    'in_production', 'ready_to_ship', 'shipped', 'delivered', 'cancelled', 'refunded',
                ]));
    }

    /**
     * As encomendas que ja ficaram presas antes da correcao: estado `paid`
     * com o pagamento pendente. Marcar o pagamento tem de as pôr a andar.
     */
    public function test_an_order_left_in_payment_confirmed_by_hand_advances_when_the_payment_arrives(): void
    {
        $order = Order::factory()->create(['status' => 'paid']);
        OrderItem::factory()->madeToOrder()->create(['order_id' => $order->id]);

        app(OrderService::class)->setPaymentStatus($order, 'paid', $this->admin);

        $this->assertSame('in_production', $order->refresh()->status);
    }

    public function test_the_detail_page_shows_items_and_a_merged_timeline(): void
    {
        $order = Order::factory()->create();
        $item = OrderItem::factory()->madeToOrder()->create(['order_id' => $order->id]);

        $orders = app(OrderService::class);
        $orders->setPaymentStatus($order, 'paid', $this->admin);
        $orders->setItemProductionStatus($item, 'printing', $this->admin);

        $this->actingAs($this->admin)
            ->get(route('admin.encomendas.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/encomendas/show')
                ->has('order.items', 1)
                // Pagamento + paid + in_production + producao do item.
                ->has('order.timeline', 4)
                ->where('order.timeline.0.kind', 'item'));
    }

    public function test_tracking_and_notes_are_saved_without_touching_state(): void
    {
        $order = Order::factory()->create();

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.detalhes', $order), [
                'tracking_number' => 'CTT123456789PT',
                'tracking_url' => 'https://ctt.pt/track/CTT123456789PT',
                'admin_note' => 'Embrulhar com papel de seda.',
                'shipping_method_name' => 'CTT Expresso',
            ]);

        $order->refresh();
        $this->assertSame('CTT123456789PT', $order->tracking_number);
        $this->assertSame('pending_payment', $order->status);
    }

    public function test_the_tracking_link_only_takes_web_addresses(): void
    {
        // Revisao de seguranca de 2026-11-27: a regra `url` aceitava
        // data:, file: e ftp:, e o link vai para o href do backoffice e para
        // o botao do email de envio.
        $order = Order::factory()->paid()->create();

        foreach (['data:text/html,<script>alert(1)</script>', 'file:///etc/passwd', 'ftp://ctt.pt/x', 'javascript://ctt.pt/%0aalert(1)'] as $url) {
            $this->actingAs($this->admin)
                ->patch(route('admin.encomendas.detalhes', $order), ['tracking_url' => $url])
                ->assertSessionHasErrors('tracking_url');
        }

        $this->actingAs($this->admin)
            ->patch(route('admin.encomendas.detalhes', $order), ['tracking_url' => 'http://ctt.pt/track/1'])
            ->assertSessionHasNoErrors();
        $this->assertSame('http://ctt.pt/track/1', $order->fresh()?->tracking_url);
    }

    public function test_non_admins_cannot_transition_orders(): void
    {
        $order = Order::factory()->paid()->create();
        $user = User::factory()->production()->create();

        $this->actingAs($user)
            ->patch(route('admin.encomendas.estado', $order), ['status' => 'shipped'])
            ->assertForbidden();

        $this->assertSame('paid', $order->refresh()->status);
    }
}
