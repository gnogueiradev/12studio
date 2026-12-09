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
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;
use Throwable;

/**
 * O clique num link de um email (`/e/{token}`): conta, lembra-o no carrinho
 * que o browser ja tem e redireciona para o URL guardado. Medicao desligada,
 * HEAD, acima do limite ou um erro da BD: redireciona sem contar. Token
 * desconhecido: a pagina inicial.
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

    public function test_a_stored_link_that_a_browser_reads_as_another_host_redirects_home(): void
    {
        // O parse_url ve `localhost`; o browser trata o `\` como `/` e ia
        // para evil.example. Tambem `user@`, e o host de outra loja.
        foreach ([
            'https://evil.example\\@localhost/x',
            'https://evil.example@localhost/x',
            'https://localhost:pw@evil.example/x',
            'https://evil.example/x',
            'javascript://localhost/%0aalert(1)',
        ] as $url) {
            $link = EmailLink::factory()->create(['url' => $url]);

            $this->get('/e/'.$link->token)->assertRedirect(route('home'));
            $this->assertSame(0, (int) $link->refresh()->clicks, $url);
        }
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

    public function test_over_the_limit_the_click_redirects_without_counting(): void
    {
        $link = EmailLink::factory()->create(['url' => 'http://localhost/produtos/x']);

        for ($i = 0; $i < 60; $i++) {
            $this->get('/e/'.$link->token)->assertRedirect('http://localhost/produtos/x');
        }

        // Acima das 60 por minuto deste IP: segue para o link, so nao conta.
        $over = $this->get('/e/'.$link->token);
        $over->assertRedirect('http://localhost/produtos/x');
        $this->assertSame(302, $over->getStatusCode());
        $this->assertSame(60, $link->refresh()->clicks);

        // Passado o minuto, volta a contar.
        $this->travel(61)->seconds();
        $this->get('/e/'.$link->token)->assertRedirect('http://localhost/produtos/x');
        $this->assertSame(61, $link->refresh()->clicks);
    }

    public function test_a_counting_error_still_redirects_to_the_stored_url_and_reports_no_token(): void
    {
        Exceptions::fake();
        $link = EmailLink::factory()->create(['url' => 'http://localhost/produtos/x']);
        // A BD recusa a escrita do clique (como um SQLITE_BUSY a meio do prune).
        DB::statement("CREATE TRIGGER email_links_busy BEFORE UPDATE ON email_links BEGIN SELECT RAISE(ABORT, 'ocupada'); END");

        $response = $this->get('/e/'.$link->token);

        $response->assertRedirect('http://localhost/produtos/x');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(0, $link->refresh()->clicks);
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Clique por contar: QueryException'
            && $e->getPrevious() === null);
        Exceptions::assertNotReported(fn (Throwable $e): bool => str_contains($e->getMessage(), $link->token));
    }

    public function test_a_lookup_error_redirects_home_and_reports_no_token(): void
    {
        Exceptions::fake();
        $token = str_repeat('c', EmailLink::TOKEN_LENGTH);
        // A procura falha: a mensagem da QueryException levava o token.
        Schema::drop('email_links');

        $this->get('/e/'.$token)->assertRedirect(route('home'));

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Clique por contar: QueryException'
            && $e->getPrevious() === null);
        Exceptions::assertNotReported(fn (Throwable $e): bool => str_contains($e->getMessage(), $token));
    }

    public function test_a_token_with_trailing_punctuation_still_opens_and_counts(): void
    {
        $link = EmailLink::factory()->create(['url' => 'http://localhost/produtos/x']);

        // Um link em texto que o cliente de email colou ao fim da frase.
        $this->get('/e/'.$link->token.'.')->assertRedirect('http://localhost/produtos/x');
        $this->get('/e/'.$link->token.')')->assertRedirect('http://localhost/produtos/x');
        $this->get('/e/'.$link->token.'),')->assertRedirect('http://localhost/produtos/x');

        $this->assertSame(3, $link->refresh()->clicks);

        // Pontuacao num token desconhecido: a pagina inicial, nao um 404.
        $this->get('/e/'.str_repeat('a', EmailLink::TOKEN_LENGTH).'.')->assertRedirect(route('home'));
    }
}
