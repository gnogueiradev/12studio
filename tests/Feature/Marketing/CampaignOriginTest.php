<?php

namespace Tests\Feature\Marketing;

use App\Marketing\CampaignOrigin;
use App\Marketing\ContactPrivacy;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\Product;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * De onde chegou quem comprou: os `utm_*` do link e o site de onde veio
 * ficam na sessao, passam ao checkout no "Pagar" e a encomenda quando o
 * Stripe diz que foi paga. Ultimo toque, sem `fbclid`, e sai aos 24 meses e
 * com o pedido de apagamento.
 */
class CampaignOriginTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const BUYER = 'ana@example.com';

    private const AD_QUERY = '?utm_source=ig&utm_medium=paid_social&utm_campaign=loja-online-dez&utm_term=ig-only&utm_content=reel-loja-online&fbclid=IwAR123';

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

    /** @return array<string, mixed>|null */
    private function storedOrigin(): ?array
    {
        $origin = session()->get(CampaignOrigin::SESSION_KEY);

        return is_array($origin) ? $origin : null;
    }

    private function cartWith(): Cart
    {
        $cart = Cart::factory()->create();
        $variant = Variant::factory()->for(Product::factory()->create(['name' => 'Vaso']))
            ->create(['price_cents' => 1500, 'size_label' => 'G']);
        CartItem::factory()->for($cart)->for($variant)->state(['qty' => 2])->create();

        return $cart;
    }

    /**
     * O "Pagar" a serio, com a origem que a visita deixou na sessao.
     *
     * @param  array<string, mixed>|null  $origin
     */
    private function pay(Cart $cart, ?array $origin): Checkout
    {
        $this->withSession($origin === null ? [] : [CampaignOrigin::SESSION_KEY => $origin])
            ->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/finalizar')
            ->post('/finalizar/pagar', [
                'name' => 'Ana Silva',
                'email' => self::BUYER,
                'phone' => '912 345 678',
                'nif' => '123456789',
                'line1' => 'Rua das Flores 12',
                'line2' => '2.º esq.',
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

    public function test_an_ad_click_follows_the_visit_to_the_paid_order(): void
    {
        $this->get(route('home').self::AD_QUERY);

        $origin = $this->storedOrigin();
        $this->assertNotNull($origin);
        $this->assertSame('ig', $origin['source']);
        $this->assertArrayNotHasKey('fbclid', $origin);

        $checkout = $this->pay($this->cartWith(), $origin);
        $this->assertSame('loja-online-dez', $checkout->campaign_origin['campaign'] ?? null);

        $this->paid($checkout)->assertNoContent();

        $order = Order::query()->sole();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('ig', $order->utm_source);
        $this->assertSame('paid_social', $order->utm_medium);
        $this->assertSame('loja-online-dez', $order->utm_campaign);
        $this->assertSame('ig-only', $order->utm_term);
        $this->assertSame('reel-loja-online', $order->utm_content);
        $this->assertNull($order->referrer_host);
    }

    public function test_a_purchase_without_origin_has_none(): void
    {
        $checkout = $this->pay($this->cartWith(), null);
        $this->assertNull($checkout->campaign_origin);

        $this->paid($checkout)->assertNoContent();

        $order = Order::query()->sole();
        foreach (CampaignOrigin::COLUMNS as $column) {
            $this->assertNull($order->getAttribute($column), $column);
        }
    }

    public function test_an_origin_older_than_thirty_days_does_not_reach_the_checkout(): void
    {
        $origin = ['source' => 'fb', 'medium' => 'paid_social', 'campaign' => 'velha', 'term' => null, 'content' => null, 'referrer' => null, 'at' => now()->subDays(31)->toIso8601String()];

        $checkout = $this->pay($this->cartWith(), $origin);

        $this->assertNull($checkout->campaign_origin);
    }

    public function test_the_referrer_only_counts_when_there_is_no_campaign_yet(): void
    {
        $this->withHeader('Referer', 'https://www.google.com/search?q=twelve')->get(route('home'));
        $this->assertSame('google.com', $this->storedOrigin()['referrer'] ?? null);

        // Um anuncio depois: ultimo toque, a campanha troca a origem.
        $this->withHeader('Referer', 'https://l.instagram.com/')->get(route('home').self::AD_QUERY);
        $this->assertSame('ig', $this->storedOrigin()['source'] ?? null);
        $this->assertSame('l.instagram.com', $this->storedOrigin()['referrer'] ?? null);

        // Outra visita sem UTMs, de outro site, nao apaga a campanha.
        $this->withHeader('Referer', 'https://www.bing.com/')->get(route('home'));
        $this->assertSame('ig', $this->storedOrigin()['source'] ?? null);

        // Nem a volta do pagamento.
        $this->withHeader('Referer', 'https://checkout.stripe.com/c/pay/cs_test')->get(route('home'));
        $this->assertSame('ig', $this->storedOrigin()['source'] ?? null);

        // Nem a navegacao dentro da loja.
        $this->withHeader('Referer', 'http://localhost/produtos')->get(route('home'));
        $this->assertSame('ig', $this->storedOrigin()['source'] ?? null);
    }

    public function test_the_return_from_the_payment_page_is_not_an_origin(): void
    {
        $this->withHeader('Referer', 'https://checkout.stripe.com/c/pay/cs_test')->get(route('home'));

        $this->assertNull($this->storedOrigin());
    }

    public function test_link_text_is_cleaned_and_cut(): void
    {
        $long = str_repeat('a', 150);

        $this->get(route('home').'?utm_source=%20fb%0A&utm_campaign='.$long.'&utm_medium=');

        $origin = $this->storedOrigin();
        $this->assertSame('fb', $origin['source'] ?? null);
        $this->assertSame(CampaignOrigin::MAX_LENGTH, mb_strlen((string) ($origin['campaign'] ?? '')));
        $this->assertNull($origin['medium'] ?? null);
    }

    public function test_the_origin_leaves_the_order_after_twenty_four_months(): void
    {
        $old = Order::factory()->create(['utm_source' => 'fb', 'utm_campaign' => 'antiga', 'referrer_host' => 'facebook.com']);
        $old->forceFill(['created_at' => now()->subMonths(25)])->saveQuietly();
        $recent = Order::factory()->create(['utm_source' => 'ig', 'utm_campaign' => 'recente']);

        $this->artisan('orders:forget-campaign-origin')->assertSuccessful();

        $old->refresh();
        $this->assertNull($old->utm_source);
        $this->assertNull($old->utm_campaign);
        $this->assertNull($old->referrer_host);
        $this->assertSame('ig', $recent->refresh()->utm_source);
    }

    public function test_erasure_takes_the_origin_out_of_the_orders(): void
    {
        $order = Order::factory()->create(['email' => self::BUYER, 'utm_source' => 'fb', 'utm_content' => 'reel']);

        app(ContactPrivacy::class)->erase(self::BUYER);

        $order->refresh();
        $this->assertNull($order->utm_source);
        $this->assertNull($order->utm_content);
    }

    public function test_the_backoffice_order_page_shows_the_origin(): void
    {
        $order = Order::factory()->create(['utm_source' => 'ig', 'utm_content' => 'reel-loja-online']);

        $this->assertSame(
            ['source' => 'ig', 'medium' => null, 'campaign' => null, 'term' => null, 'content' => 'reel-loja-online', 'referrer' => null],
            CampaignOrigin::present($order->getAttributes()),
        );
        $this->assertNull(CampaignOrigin::present(Order::factory()->create()->getAttributes()));
    }
}
