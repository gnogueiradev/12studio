<?php

namespace Tests\Feature\Gifts;

use App\Mail\OrderConfirmationMail;
use App\Mcp\Presenters\OrderPresenter;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\GiftCampaign;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\CartQuoter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O brinde do retrato do checkout ate a encomenda: vai a 0 €, nao entra no
 * Stripe e a linha da encomenda fica ligada a campanha.
 */
class GiftCheckoutTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private Variant $gift;

    private GiftCampaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        RateLimiter::clear('cart');
        RateLimiter::clear('checkout');

        $this->gift = Variant::factory()
            ->for(Product::factory()->create(['name' => 'Porta-chaves']))
            ->create(['price_cents' => 299, 'size_label' => 'P']);
        $this->campaign = GiftCampaign::factory()->running()
            ->withTier(4000, $this->gift)
            ->create(['name' => 'Lançamento']);
    }

    /** Vaso a 15 € × 3 = 45 €: chega ao escalao de 40 € e tem portes gratis. */
    private function cart(): Cart
    {
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)
            ->for(Variant::factory()->for(Product::factory()->create(['name' => 'Vaso']))->create(['price_cents' => 1500]))
            ->create(['qty' => 3]);

        return $cart;
    }

    private function pay(Cart $cart, int $expectedTotalCents): Checkout
    {
        $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/finalizar')
            ->post('/finalizar/pagar', [
                'name' => 'Ana Silva',
                'email' => 'ana@example.com',
                'phone' => '912 345 678',
                'line1' => 'Rua das Flores 12',
                'postal_code' => '1000-001',
                'city' => 'Lisboa',
                'terms' => '1',
                'expected_total_cents' => $expectedTotalCents,
            ])
            ->assertSessionHasNoErrors();

        return Checkout::query()->orderByDesc('id')->firstOrFail();
    }

    /** @return TestResponse<Response> */
    private function complete(Checkout $checkout): TestResponse
    {
        $session = $this->stripe['sessions'][(string) $checkout->stripe_session_id];
        unset($session['request'], $session['url']);
        $this->stripePaymentIntent('pi_123', ['latest_charge' => ['payment_method_details' => ['type' => 'card']]]);

        $body = (string) json_encode([
            'id' => 'evt_'.Str::random(16),
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [...$session, 'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_123']],
        ]);
        $timestamp = now()->getTimestamp();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", self::stripeWebhookSecret());

        return $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    public function test_snapshot_carries_gift_line_and_total_is_unchanged(): void
    {
        $checkout = $this->pay($this->cart(), 4500);

        $this->assertSame(4500, $checkout->total_cents);
        $this->assertSame(4500, $checkout->subtotal_cents);
        $this->assertCount(2, $checkout->items_snapshot);

        $gift = $checkout->items_snapshot[1];
        $this->assertSame($this->gift->id, $gift['variant_id']);
        $this->assertSame($this->campaign->id, $gift['gift_campaign_id']);
        $this->assertSame(0, $gift['unit_price_cents']);
        $this->assertSame(0, $gift['line_total_cents']);
        $this->assertNull($checkout->items_snapshot[0]['gift_campaign_id']);
    }

    public function test_stripe_payload_has_no_zero_line(): void
    {
        $checkout = $this->pay($this->cart(), 4500);

        $request = $this->stripe['sessions'][(string) $checkout->stripe_session_id]['request'];
        $lines = $request['line_items'];

        // So o vaso: o brinde a 0 € nao vai (o Stripe recusa linhas a zero).
        $this->assertCount(1, $lines);
        $this->assertSame(3, (int) $lines[0]['quantity']);
        foreach ($lines as $line) {
            if (isset($line['price_data'])) {
                $this->assertGreaterThan(0, (int) $line['price_data']['unit_amount']);
            }
        }
    }

    public function test_paid_checkout_creates_gift_order_item(): void
    {
        $this->complete($this->pay($this->cart(), 4500))->assertNoContent();

        $order = Order::query()->sole();
        $this->assertSame(4500, $order->total_cents);

        $item = $order->items()->where('gift_campaign_id', $this->campaign->id)->sole();
        $this->assertSame($this->gift->id, $item->variant_id);
        $this->assertSame(0, $item->unit_price_cents);
        $this->assertSame(0, $item->line_total_cents);
        $this->assertSame(1, $item->qty);
        $this->assertSame('Brinde da campanha «Lançamento»', $item->price_override_reason);
        $this->assertTrue($item->isGift());

        $paid = $order->items()->whereNull('gift_campaign_id')->sole();
        $this->assertSame('Vaso', $paid->product_name);
    }

    public function test_gift_honoured_after_campaign_ended(): void
    {
        $checkout = $this->pay($this->cart(), 4500);

        $this->campaign->update(['is_active' => false]);

        $this->complete($checkout)->assertNoContent();

        $this->assertSame(1, Order::query()->sole()->items()->where('gift_campaign_id', $this->campaign->id)->count());
    }

    public function test_old_snapshot_without_gift_key_still_creates_order(): void
    {
        $checkout = $this->pay($this->cart(), 4500);
        $checkout->update(['items_snapshot' => array_map(function (array $line): array {
            unset($line['gift_campaign_id']);

            return $line;
        }, array_slice($checkout->items_snapshot, 0, 1))]);

        $this->complete($checkout)->assertNoContent();

        $this->assertSame(0, Order::query()->sole()->items()->whereNotNull('gift_campaign_id')->count());
    }

    public function test_confirmation_mail_shows_gift_label(): void
    {
        $this->complete($this->pay($this->cart(), 4500))->assertNoContent();

        $html = (new OrderConfirmationMail(Order::query()->sole()))->render();

        $this->assertStringContainsString('Oferta', $html);
    }

    public function test_purchase_page_marks_gift(): void
    {
        $checkout = $this->pay($this->cart(), 4500);
        $this->complete($checkout)->assertNoContent();

        $this->get('/compra/'.$checkout->refresh()->token)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('purchase.lines.1.isGift', true)
                ->where('purchase.lines.0.isGift', false));
    }

    /** O formulario do "Pagar", com o que mais vier. */
    private function payForm(int $expectedTotalCents, array $extra = []): array
    {
        return [
            'name' => 'Ana Silva',
            'email' => 'ana@example.com',
            'phone' => '912 345 678',
            'line1' => 'Rua das Flores 12',
            'postal_code' => '1000-001',
            'city' => 'Lisboa',
            'terms' => '1',
            'expected_total_cents' => $expectedTotalCents,
            ...$extra,
        ];
    }

    /**
     * Um codigo de 10 € de uso unico por email (fica "pending_email" no
     * carrinho) e um escalao de 20 € com duas opcoes: no carrinho (45 €)
     * vale o de 40 €; com o email (35 €) vale o de 20 €, que pede escolha.
     *
     * @return array{0: Cart, 1: Variant}
     */
    private function cartWithEmailBoundCode(): array
    {
        $x = Variant::factory()->for(Product::factory()->create(['name' => 'Íman']))->create();
        $y = Variant::factory()->for(Product::factory()->create(['name' => 'Marcador']))->create();
        $this->campaign->tiers()->create(['min_cents' => 2000, 'sort_order' => 0])->variants()->attach([$x->id, $y->id]);
        PromoCode::factory()->create(['code' => 'OLA10', 'value' => 1000, 'single_use_per_email' => true]);

        $cart = $this->cart();
        $cart->update(['promo_code' => 'OLA10']);

        return [$cart, $x];
    }

    public function test_paying_without_choosing_the_gift_says_so(): void
    {
        [$cart] = $this->cartWithEmailBoundCode();
        $total = app(CartQuoter::class)->quote($cart, 'ana@example.com')->totalCents;

        $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/finalizar')
            ->post('/finalizar/pagar', $this->payForm($total))
            ->assertSessionHasErrors(['cart' => trans('store.checkout.errors.gift_choice')]);

        $this->assertSame(0, Checkout::query()->count());
    }

    public function test_email_bound_code_lets_customer_choose_the_lower_tier_gift(): void
    {
        [$cart, $x] = $this->cartWithEmailBoundCode();

        // A escolha leva o email do checkout: o escalao e o de 20 €.
        $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/finalizar')
            ->post('/carrinho/brinde', ['variant_id' => $x->id, 'email' => 'ana@example.com'])
            ->assertSessionHasNoErrors();

        $quote = app(CartQuoter::class)->quote($cart->refresh(), 'ana@example.com');
        $this->assertSame($x->id, $quote->gift?->line?->variant->id);

        $checkout = $this->pay($cart, $quote->totalCents);
        $this->assertSame($x->id, collect($checkout->items_snapshot)->firstWhere('gift_campaign_id', $this->campaign->id)['variant_id']);
    }

    public function test_a_signed_in_customer_sees_the_gift_of_their_email(): void
    {
        [$cart] = $this->cartWithEmailBoundCode();
        $customer = User::factory()->create(['email' => 'ana@example.com']);
        $cart->update(['user_id' => $customer->id]);

        $this->actingAs($customer, 'customer')
            ->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->get('/carrinho')
            ->assertInertia(fn (Assert $page) => $page
                ->where('cart.gift.tierMinCents', 2000)
                ->where('cart.gift.needsChoice', true));
    }

    public function test_pay_refuses_when_the_shown_gift_changed(): void
    {
        $cart = $this->cart();
        // O cliente viu o porta-chaves; entretanto a campanha acabou.
        $this->campaign->update(['ends_at' => now()->subMinute()]);

        $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/finalizar')
            ->post('/finalizar/pagar', $this->payForm(4500, ['expected_gift_variant_id' => $this->gift->id]))
            ->assertSessionHasErrors(['cart' => trans('store.checkout.errors.gift_changed')]);

        $this->assertSame(0, Checkout::query()->count());

        // Com o resumo novo (sem brinde: 0), paga.
        $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/finalizar')
            ->post('/finalizar/pagar', $this->payForm(4500, ['expected_gift_variant_id' => 0]))
            ->assertSessionHasNoErrors();
    }

    public function test_backoffice_and_mcp_mark_the_gift_line(): void
    {
        $this->complete($this->pay($this->cart(), 4500));
        $order = Order::query()->sole();
        $gift = $order->items()->whereNotNull('gift_campaign_id')->sole();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.encomendas.show', $order))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.items', fn ($items) => collect($items)->firstWhere('id', $gift->id)['isGift'] === true));

        $this->assertTrue(OrderPresenter::item($gift)['is_gift']);
    }
}
