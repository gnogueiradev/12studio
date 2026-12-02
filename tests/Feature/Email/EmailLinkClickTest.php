<?php

namespace Tests\Feature\Email;

use App\Automations\AbandonedCartAutomation;
use App\Email\Tracking\Clicks;
use App\Email\Tracking\ClickTracking;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\EmailLink;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O clique num link de um email (`/e/{token}`): conta, lembra-o no carrinho
 * que o browser ja tem e redireciona para o URL guardado. Medicao desligada,
 * HEAD ou token desconhecido: redireciona sem contar.
 */
class EmailLinkClickTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true, 'app.url' => 'http://localhost']);
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        app(ClickTracking::class)->enable();
        RateLimiter::clear('email-links');
    }

    private function cookie(): string
    {
        return (string) config('shop.cart.cookie');
    }

    private function attributionOf(Cart $cart): ?string
    {
        $value = DB::table('carts')->where('id', $cart->id)->value('attribution');

        return is_string($value) ? $value : null;
    }

    public function test_a_click_counts_and_redirects_to_the_stored_url(): void
    {
        $link = EmailLink::factory()->create(['url' => 'http://localhost/produtos/chaveiro?a=1&b=2']);

        $first = $this->get('/e/'.$link->token);

        $first->assertRedirect('http://localhost/produtos/chaveiro?a=1&b=2');
        $this->assertSame(302, $first->getStatusCode());
        $first->assertHeader('Referrer-Policy', 'no-referrer');
        $first->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', (string) $first->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $first->headers->get('Cache-Control'));

        $link->refresh();
        $this->assertSame(1, $link->clicks);
        $this->assertNotNull($link->first_clicked_at);
        $firstAt = $link->first_clicked_at;

        $this->travel(2)->hours();
        $this->get('/e/'.$link->token)->assertRedirect();

        $link->refresh();
        $this->assertSame(2, $link->clicks);
        $this->assertTrue($firstAt->equalTo($link->first_clicked_at));
        $this->assertTrue($link->last_clicked_at->greaterThan($firstAt));
    }

    public function test_a_click_sets_the_attribution_on_the_existing_cart_without_touching_updated_at(): void
    {
        $cart = Cart::factory()->create();
        DB::table('carts')->where('id', $cart->id)->update(['updated_at' => '2026-01-01 10:00:00']);
        $link = EmailLink::factory()->create();

        $this->withCookie($this->cookie(), $cart->token)->get('/e/'.$link->token)->assertRedirect();

        $attribution = json_decode((string) $this->attributionOf($cart), true);
        $this->assertSame($link->id, $attribution['link_id']);
        $this->assertNotFalse(strtotime((string) $attribution['clicked_at']));
        $this->assertSame('2026-01-01 10:00:00', DB::table('carts')->where('id', $cart->id)->value('updated_at'));
    }

    public function test_a_click_without_a_cart_creates_no_cart_and_sets_no_cookie(): void
    {
        $link = EmailLink::factory()->create();

        $response = $this->get('/e/'.$link->token);

        $response->assertRedirect();
        $this->assertNull($response->getCookie($this->cookie()));
        $this->assertSame(0, Cart::query()->count());
        $this->assertSame(1, $link->refresh()->clicks);
    }

    public function test_tracking_off_redirects_without_counting(): void
    {
        app(ClickTracking::class)->disable();
        $cart = Cart::factory()->create();
        $link = EmailLink::factory()->create(['url' => 'http://localhost/produtos/x']);

        $this->withCookie($this->cookie(), $cart->token)->get('/e/'.$link->token)
            ->assertRedirect('http://localhost/produtos/x');

        $this->assertSame(0, $link->refresh()->clicks);
        $this->assertNull($link->first_clicked_at);
        $this->assertNull($this->attributionOf($cart));
    }

    public function test_head_requests_do_not_count(): void
    {
        $cart = Cart::factory()->create();
        $link = EmailLink::factory()->create(['url' => 'http://localhost/produtos/x']);

        $this->withCookie($this->cookie(), $cart->token)->call('HEAD', '/e/'.$link->token)
            ->assertRedirect('http://localhost/produtos/x');

        $this->assertSame(0, $link->refresh()->clicks);
        $this->assertNull($this->attributionOf($cart));
    }

    public function test_unknown_or_malformed_token_redirects_home(): void
    {
        $this->get('/e/'.str_repeat('a', EmailLink::TOKEN_LENGTH))->assertRedirect(route('home'));
        $this->get('/e/curto')->assertRedirect(route('home'));
        $this->get('/e/'.str_repeat('a', 40))->assertRedirect(route('home'));
    }

    public function test_the_route_wins_over_the_landing_page_catch_all_and_works_with_the_store_closed(): void
    {
        config(['access.store_open' => false]);
        $link = EmailLink::factory()->create(['url' => 'http://localhost/produtos/x']);

        $this->get('/e/'.$link->token)->assertRedirect('http://localhost/produtos/x');

        $this->assertSame(1, $link->refresh()->clicks);
    }

    public function test_a_recovered_cart_link_still_opens_through_e(): void
    {
        $saved = Cart::factory()->create();
        $variant = Variant::factory()->create();
        CartItem::factory()->create(['cart_id' => $saved->id, 'variant_id' => $variant->id, 'qty' => 1]);
        $url = AbandonedCartAutomation::recoveryUrl($saved);
        $this->assertStringContainsString('&signature=', $url);
        $link = EmailLink::factory()->create(['url' => $url]);

        $redirect = $this->get('/e/'.$link->token);
        $redirect->assertRedirect($url);

        $target = (string) $redirect->headers->get('Location');
        $this->assertNotSame(403, $this->get($target)->getStatusCode());
        $this->get($target)->assertRedirect();
    }

    public function test_a_click_on_a_fresh_browser_starts_no_session_and_sets_no_cookie(): void
    {
        $link = EmailLink::factory()->create();
        $sessions = DB::table('sessions')->count();

        $known = $this->get('/e/'.$link->token);
        $unknown = $this->get('/e/'.str_repeat('b', EmailLink::TOKEN_LENGTH));

        $known->assertRedirect();
        $unknown->assertRedirect(route('home'));
        $this->assertSame([], $known->headers->getCookies());
        $this->assertSame([], $unknown->headers->getCookies());
        $this->assertSame($sessions, DB::table('sessions')->count());
    }

    public function test_last_clicked_at_never_goes_backwards(): void
    {
        $link = EmailLink::factory()->create();
        $clicks = app(Clicks::class);
        $newer = CarbonImmutable::parse('2026-12-02 12:00:00');
        $older = CarbonImmutable::parse('2026-12-02 11:00:00');

        $clicks->record($link, null, $newer);
        $clicks->record($link->fresh(), null, $older);

        $link->refresh();
        $this->assertSame(2, $link->clicks);
        $this->assertTrue($newer->equalTo($link->last_clicked_at));
        $this->assertTrue($older->equalTo($link->first_clicked_at) || $newer->equalTo($link->first_clicked_at));
    }

    public function test_clicks_are_throttled_per_ip(): void
    {
        $link = EmailLink::factory()->create();

        for ($i = 0; $i < 60; $i++) {
            $this->get('/e/'.$link->token)->assertRedirect();
        }

        $this->get('/e/'.$link->token)->assertStatus(429);
    }
}
