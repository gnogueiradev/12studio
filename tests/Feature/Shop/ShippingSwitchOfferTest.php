<?php

namespace Tests\Feature\Shop;

use App\Mail\ShippingSwitchOfferMail;
use App\Models\Order;
use App\Models\ShippingSwitchOffer;
use App\Models\User;
use App\Services\OrderService;
use App\Shop\ShippingSwitchOffers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * A proposta de envio por CTT: o dono nao consegue combinar a entrega em mao
 * e o cliente paga os portes para a receber pelos CTT.
 */
class ShippingSwitchOfferTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function handOrder(array $attributes = []): Order
    {
        return Order::factory()->paid()->create(['delivery_method' => 'hand', 'subtotal_cents' => 3000, ...$attributes]);
    }

    public function test_the_owner_offers_ctt_on_a_paid_hand_delivery(): void
    {
        Mail::fake();
        $order = $this->handOrder();

        $offer = app(ShippingSwitchOffers::class)->offer($order, $this->admin);

        $this->assertSame('offered', $offer->status);
        $this->assertSame(450, $offer->amount_cents);
        $this->assertSame(64, strlen($offer->token));
        $this->assertTrue($offer->isOpen());
        $this->assertSame($offer->getKey(), $order->openShippingSwitchOffer()?->getKey());
        $this->assertStringContainsString('/portes/'.$offer->token, app(ShippingSwitchOffers::class)->url($offer));
        Mail::assertQueued(ShippingSwitchOfferMail::class, fn (ShippingSwitchOfferMail $mail): bool => $mail->hasTo($order->email));
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'note' => 'Proposto envio por CTT (4,50 €)',
        ]);
    }

    public function test_an_order_without_email_still_gets_the_offer_but_no_mail(): void
    {
        Mail::fake();
        $order = $this->handOrder(['email' => null]);

        $offer = app(ShippingSwitchOffers::class)->offer($order, $this->admin);

        $this->assertTrue($offer->isOpen());
        Mail::assertNothingQueued();
    }

    public function test_it_is_450_even_above_free_shipping(): void
    {
        Mail::fake();
        $order = $this->handOrder(['subtotal_cents' => 3000, 'total_cents' => 3000]);

        $this->assertSame(450, app(ShippingSwitchOffers::class)->offer($order, $this->admin)->amount_cents);
    }

    public function test_only_one_open_offer_per_order(): void
    {
        Mail::fake();
        $order = $this->handOrder();
        app(ShippingSwitchOffers::class)->offer($order, $this->admin);

        $this->expectException(RuntimeException::class);

        app(ShippingSwitchOffers::class)->offer($order->fresh(), $this->admin);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function refused(): array
    {
        return [
            'post' => [['delivery_method' => 'post']],
            'unpaid' => [['payment_status' => 'pending', 'status' => 'pending_payment']],
            'delivered' => [['status' => 'delivered']],
            'cancelled' => [['status' => 'cancelled']],
            'refunded' => [['status' => 'refunded']],
        ];
    }

    /** @param array<string, mixed> $attributes */
    #[DataProvider('refused')]
    public function test_no_offer_for_post_orders_unpaid_or_closed(array $attributes): void
    {
        Mail::fake();
        $order = $this->handOrder($attributes);

        $this->expectException(RuntimeException::class);

        app(ShippingSwitchOffers::class)->offer($order, $this->admin);
    }

    public function test_delivering_by_hand_withdraws_the_offer(): void
    {
        Mail::fake();
        $order = $this->handOrder();
        $offer = app(ShippingSwitchOffers::class)->offer($order, $this->admin);

        app(OrderService::class)->transitionOrder($order->fresh(), 'delivered', $this->admin);

        $offer->refresh();
        $this->assertSame('withdrawn', $offer->status);
        $this->assertNotNull($offer->withdrawn_at);
        $this->assertNull($order->fresh()->openShippingSwitchOffer());
    }

    public function test_cancelling_withdraws_the_offer(): void
    {
        Mail::fake();
        $order = $this->handOrder();
        $offer = app(ShippingSwitchOffers::class)->offer($order, $this->admin);

        app(OrderService::class)->transitionOrder($order->fresh(), 'cancelled', $this->admin);

        $this->assertSame('withdrawn', $offer->fresh()->status);
    }

    public function test_the_dashboard_moves_it_to_waiting(): void
    {
        Mail::fake();
        $order = $this->handOrder();

        $this->actingAs($this->admin)->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('todo.handToArrange', 1)
                ->where('todo.handWaiting', 0));

        app(ShippingSwitchOffers::class)->offer($order, $this->admin);

        $this->actingAs($this->admin)->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('todo.handToArrange', 0)
                ->where('todo.handWaiting', 1));
    }

    public function test_the_admin_routes_need_an_admin(): void
    {
        $order = $this->handOrder();

        $this->post(route('admin.encomendas.proposta-ctt.propor', $order))->assertRedirect(route('login'));
        $this->delete(route('admin.encomendas.proposta-ctt.retirar', $order))->assertRedirect(route('login'));
    }

    public function test_the_admin_offers_and_withdraws_from_the_order_page(): void
    {
        Mail::fake();
        $order = $this->handOrder();

        $this->actingAs($this->admin)->post(route('admin.encomendas.proposta-ctt.propor', $order))->assertRedirect();

        $this->actingAs($this->admin)->get(route('admin.encomendas.show', $order))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.canOfferShipping', false)
                ->where('order.shippingOffer.status', 'offered')
                ->where('order.shippingOffer.amountCents', 450)
                ->has('order.shippingOffer.url'));

        $this->actingAs($this->admin)->delete(route('admin.encomendas.proposta-ctt.retirar', $order))->assertRedirect();

        $this->assertSame(1, ShippingSwitchOffer::query()->where('status', 'withdrawn')->count());
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'note' => 'Proposta de envio por CTT retirada',
        ]);
    }

    public function test_the_order_page_only_offers_when_it_would_be_accepted(): void
    {
        $this->actingAs($this->admin)->get(route('admin.encomendas.show', $this->handOrder()))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.canOfferShipping', true)
                ->where('order.shippingOffer', null));

        $this->actingAs($this->admin)->get(route('admin.encomendas.show', $this->handOrder(['delivery_method' => 'post'])))
            ->assertInertia(fn (Assert $page) => $page->where('order.canOfferShipping', false));
    }
}
