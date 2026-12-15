<?php

namespace Tests\Feature\Shop;

use App\Email\Locale\LocalizedEmails;
use App\Mail\ShippingSwitchOfferMail;
use App\Models\Order;
use App\Models\ShippingSwitchOffer;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SettingService;
use App\Services\StoreSettings;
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
            'shipped' => [['status' => 'shipped']],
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

    public function test_marking_it_shipped_withdraws_the_offer(): void
    {
        Mail::fake();
        $order = $this->handOrder();
        $offer = app(ShippingSwitchOffers::class)->offer($order, $this->admin);
        $order->items()->update(['production_status' => 'ready']);
        app(OrderService::class)->transitionOrder($order->fresh(), 'ready_to_ship', $this->admin);

        app(OrderService::class)->transitionOrder($order->fresh(), 'shipped', $this->admin);

        $this->assertSame('withdrawn', $offer->fresh()->status);
        $this->assertFalse(ShippingSwitchOffers::payable($offer->fresh(), $order->fresh()));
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
                ->where('order.shippingOfferAmountCents', 450)
                ->where('order.shippingOffer', null));

        $this->actingAs($this->admin)->get(route('admin.encomendas.show', $this->handOrder(['delivery_method' => 'post'])))
            ->assertInertia(fn (Assert $page) => $page->where('order.canOfferShipping', false));

        $this->actingAs($this->admin)->get(route('admin.encomendas.show', $this->handOrder(['status' => 'shipped'])))
            ->assertInertia(fn (Assert $page) => $page->where('order.canOfferShipping', false));
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function renderedLanguages(): array
    {
        return [
            'pt' => ['pt', 'Encomenda 2026-0042: recebê-la pelos CTT', 'Pagar 4,50 € e receber pelos CTT', ''],
            'fr' => ['fr', 'Commande 2026-0042 : la recevoir par CTT', 'Payer 4,50 € et la recevoir par CTT', '/fr'],
        ];
    }

    #[DataProvider('renderedLanguages')]
    public function test_the_mail_renders_in_the_orders_language(string $locale, string $subject, string $button, string $prefix): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'es', 'en', 'fr']);
        app(LocalizedEmails::class)->enable();
        $order = $this->handOrder([
            'order_number' => '2026-0042',
            'sales_channel' => 'website',
            'locale' => $locale,
        ]);
        $offer = ShippingSwitchOffer::factory()->create(['order_id' => $order->id]);
        $url = app(ShippingSwitchOffers::class)->url($offer);

        $mail = (new ShippingSwitchOfferMail($order, $offer, $url))->locale($locale);
        $html = $mail->render();

        $this->assertSame($subject, $mail->envelope()->subject);
        $this->assertStringContainsString('4,50 €', $html);
        $this->assertStringContainsString($button, $html);
        $this->assertStringContainsString('/portes/'.$offer->token, $html);
        $this->assertSame(rtrim((string) config('app.url'), '/').$prefix.'/portes/'.$offer->token, $url);
        $this->assertStringContainsString($url, $html);
    }

    public function test_a_second_offer_is_refused_even_with_a_stale_order_instance(): void
    {
        Mail::fake();
        $order = $this->handOrder();
        $stale = Order::query()->findOrFail($order->id);
        app(ShippingSwitchOffers::class)->offer($order, $this->admin);

        try {
            app(ShippingSwitchOffers::class)->offer($stale, $this->admin);
            $this->fail('A segunda proposta devia ser recusada.');
        } catch (RuntimeException) {
            $this->assertSame(1, ShippingSwitchOffer::query()->count());
            Mail::assertQueuedCount(1);
        }
    }
}
