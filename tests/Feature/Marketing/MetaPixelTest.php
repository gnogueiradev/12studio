<?php

namespace Tests\Feature\Marketing;

use App\Jobs\SendMetaPurchase;
use App\Marketing\MetaPixel;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Store\CookieConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O Pixel da Meta e a Conversions API: so com META_PIXEL_ID, so com a
 * categoria `marketing` aceite, e a compra vai pelo servidor com o mesmo
 * event_id do browser.
 */
class MetaPixelTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const PIXEL = '123456789012345';

    private const FBP = 'fb.1.1765700000000.1234567890';

    private const BUYER = 'Ana@Example.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true, 'app.url' => 'http://localhost']);
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        RateLimiter::clear('cart');
        RateLimiter::clear('checkout');
    }

    private function enablePixel(bool $server = true): void
    {
        config([
            'services.meta.pixel_id' => self::PIXEL,
            'services.meta.capi_token' => $server ? 'token-de-teste' : null,
            'services.meta.graph_version' => 'v25.0',
        ]);
    }

    /** @param  list<string>  $categories */
    private function withConsent(array $categories): static
    {
        return $this->withCookie(CookieConsent::COOKIE, (string) json_encode([
            'v' => CookieConsent::VERSION,
            'id' => (string) Str::uuid(),
            'c' => $categories,
            'o' => [CookieConsent::MEDIA, CookieConsent::MARKETING],
            't' => now()->timestamp,
        ]));
    }

    private function cartWith(): Cart
    {
        $cart = Cart::factory()->create();
        $variant = Variant::factory()->for(Product::factory()->create(['name' => 'Vaso']))
            ->create(['price_cents' => 1500, 'size_label' => 'G']);
        CartItem::factory()->for($cart)->for($variant)->state(['qty' => 2])->create();

        return $cart;
    }

    private function pay(Cart $cart, string $fbp = self::FBP): Checkout
    {
        $this->withUnencryptedCookie('_fbp', $fbp)
            ->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->withHeader('User-Agent', 'Mozilla/5.0 (Teste)')
            ->from('/finalizar')
            ->post('/finalizar/pagar', [
                'name' => 'Ana Silva',
                'email' => self::BUYER,
                'phone' => '912 345 678',
                'nif' => '123456789',
                'line1' => 'Rua das Flores 12',
                'line2' => null,
                'postal_code' => '1000-001',
                'city' => 'Lisboa',
                'terms' => '1',
                'expected_total_cents' => 3000,
            ])
            ->assertSessionHasNoErrors();

        return Checkout::query()->orderByDesc('id')->firstOrFail();
    }

    /** @return TestResponse<Response> */
    private function paid(Checkout $checkout): TestResponse
    {
        $session = $this->stripe['sessions'][(string) $checkout->stripe_session_id];
        unset($session['request'], $session['url']);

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

    public function test_without_a_pixel_id_nothing_changes(): void
    {
        $this->get(route('home'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('storefront.metaPixelId', null)
                ->where('storefront.cookies.offered', fn ($offered) => ! collect($offered)->contains(CookieConsent::MARKETING)));

        $policy = (string) $this->get(route('home'))->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('facebook', $policy);
    }

    public function test_with_a_pixel_id_the_store_offers_the_category_and_allows_the_script(): void
    {
        $this->enablePixel();

        $response = $this->get(route('home'));
        $response->assertInertia(fn (Assert $page) => $page
            ->where('storefront.metaPixelId', self::PIXEL)
            ->where('storefront.cookies.offered', fn ($offered) => collect($offered)->contains(CookieConsent::MARKETING))
            ->where('storefront.cookies.decided', false));

        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://connect.facebook.net', $policy);
        $this->assertStringContainsString('img-src', $policy);
        $this->assertStringNotContainsString("'unsafe-inline' https://connect", $policy);
    }

    public function test_the_backoffice_never_allows_the_pixel(): void
    {
        $this->enablePixel();
        $admin = User::factory()->admin()->create();

        $policy = (string) $this->actingAs($admin)->get(route('dashboard'))->headers->get('Content-Security-Policy');

        $this->assertStringNotContainsString('facebook', $policy);
    }

    public function test_without_marketing_consent_the_checkout_keeps_nothing_and_no_purchase_goes_out(): void
    {
        $this->enablePixel();
        Queue::fake([SendMetaPurchase::class]);

        $checkout = $this->withConsent([CookieConsent::MEDIA])->pay($this->cartWith());
        $this->assertNull($checkout->meta_signals);

        $this->paid($checkout)->assertNoContent();

        // O job sai na mesma (a encomenda e da montra), mas nao manda nada.
        Queue::assertPushed(SendMetaPurchase::class);
        $this->assertNull(MetaPixel::purchaseEvent(Order::query()->sole()));
    }

    public function test_with_consent_the_paid_order_goes_to_the_conversions_api_with_the_browser_event_id(): void
    {
        $this->enablePixel();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        $checkout = $this->withConsent([CookieConsent::MARKETING])->pay($this->cartWith());
        $this->assertSame(self::FBP, $checkout->meta_signals['fbp'] ?? null);
        $this->assertSame('Mozilla/5.0 (Teste)', $checkout->meta_signals['user_agent'] ?? null);

        $this->paid($checkout)->assertNoContent();
        $order = Order::query()->sole();

        Http::assertSent(function (HttpRequest $request) use ($order): bool {
            $event = $request['data'][0] ?? [];

            return $request->url() === 'https://graph.facebook.com/v25.0/'.self::PIXEL.'/events'
                && $request['access_token'] === 'token-de-teste'
                && $event['event_name'] === 'Purchase'
                && $event['event_id'] === 'order-'.$order->order_number
                && $event['action_source'] === 'website'
                && $event['custom_data']['value'] === 30.0
                && $event['custom_data']['currency'] === 'EUR'
                && $event['user_data']['em'] === hash('sha256', 'ana@example.com')
                && $event['user_data']['ph'] === hash('sha256', '351912345678')
                && $event['user_data']['fbp'] === self::FBP
                && ! str_contains($request->url(), 'access_token');
        });
    }

    public function test_a_forged_fbp_cookie_is_not_kept(): void
    {
        $this->enablePixel();

        $checkout = $this->withConsent([CookieConsent::MARKETING])
            ->pay($this->cartWith(), fbp: 'fb.1.<script>');

        $this->assertIsArray($checkout->meta_signals);
        $this->assertArrayHasKey('fbp', $checkout->meta_signals);
        $this->assertNull($checkout->meta_signals['fbp']);
    }

    public function test_without_the_server_token_the_pixel_runs_but_nothing_is_queued(): void
    {
        $this->enablePixel(server: false);
        Queue::fake([SendMetaPurchase::class]);

        $checkout = $this->withConsent([CookieConsent::MARKETING])->pay($this->cartWith());
        $this->paid($checkout)->assertNoContent();

        Queue::assertNotPushed(SendMetaPurchase::class);
    }

    public function test_a_refused_event_is_logged_and_not_retried(): void
    {
        $this->enablePixel();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid parameter']], 400)]);

        $checkout = $this->withConsent([CookieConsent::MARKETING])->pay($this->cartWith());
        $this->paid($checkout)->assertNoContent();

        // So os pedidos a Meta: o fakeStripe() tambem passa pelo Http::fake.
        $this->assertCount(1, Http::recorded(
            fn (HttpRequest $request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/'),
        ));
    }
}
