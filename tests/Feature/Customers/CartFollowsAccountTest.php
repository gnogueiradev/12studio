<?php

namespace Tests\Feature\Customers;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O carrinho de quem tem conta fica com a conta: sair larga-o do browser (o
 * que se mexer depois nasce num carrinho novo, de visitante) e entrar num
 * browser sem carrinho com artigos traz de volta o ultimo da conta.
 */
class CartFollowsAccountTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const PASSWORD = 'palavra-passe-certa';

    private string $cookie;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        RateLimiter::clear('cart');
        $this->cookie = (string) config('shop.cart.cookie');
    }

    private function customer(): User
    {
        return User::factory()->create(['email' => 'ana@exemplo.pt', 'password' => self::PASSWORD]);
    }

    private function cartOf(?User $user, int $minutesAgo = 0, bool $withItems = true): Cart
    {
        $cart = Cart::factory()->create(['user_id' => $user?->id]);

        if ($withItems) {
            CartItem::factory()->create(['cart_id' => $cart->id]);
        }

        $cart->forceFill(['updated_at' => now()->subMinutes($minutesAgo)])->saveQuietly();

        return $cart;
    }

    public function test_signing_out_lets_go_of_the_cart_and_it_stays_with_the_account(): void
    {
        $ana = $this->customer();
        $cart = $this->cartOf($ana);

        $response = $this->actingAs($ana, 'customer')->withCookie($this->cookie, $cart->token)
            ->post('/conta/sair');

        $response->assertCookieExpired($this->cookie);
        $this->assertSame($ana->id, $cart->refresh()->user_id);
        $this->assertSame(1, $cart->items()->count());
    }

    public function test_what_is_added_after_signing_out_goes_to_a_new_cart(): void
    {
        $ana = $this->customer();
        $cart = $this->cartOf($ana);
        $this->actingAs($ana, 'customer')->withCookie($this->cookie, $cart->token)->post('/conta/sair');
        Auth::forgetGuards();

        // O browser ja nao manda o cookie: o carrinho e outro, sem dono. (A
        // fila de cookies e do app, que nos testes passa de pedido a pedido.)
        Cookie::flushQueuedCookies();
        $this->defaultCookies = [];
        $variant = $cart->items()->sole()->variant;
        $response = $this->post('/carrinho/itens', ['variant_id' => $variant->id, 'qty' => 1]);
        $response->assertSessionHasNoErrors();
        $token = (string) $response->getCookie($this->cookie)?->getValue();

        $this->assertNotSame($cart->token, $token);
        $this->assertNull(Cart::query()->where('token', $token)->sole()->user_id);
        $this->assertSame($ana->id, $cart->refresh()->user_id);
    }

    public function test_signing_in_without_a_cart_brings_back_the_latest_cart_of_the_account(): void
    {
        $ana = $this->customer();
        $this->cartOf($ana, minutesAgo: 120);
        $latest = $this->cartOf($ana, minutesAgo: 30);
        $this->cartOf($ana, minutesAgo: 5, withItems: false);
        $this->cartOf(null, minutesAgo: 1);

        $response = $this->post('/entrar', ['email' => 'ana@exemplo.pt', 'password' => self::PASSWORD]);

        $response->assertRedirect('/conta');
        $this->assertSame($latest->token, $response->getCookie($this->cookie)?->getValue());
    }

    public function test_signing_in_with_an_empty_cart_in_the_browser_also_brings_it_back(): void
    {
        $ana = $this->customer();
        $mine = $this->cartOf($ana, minutesAgo: 30);
        $empty = $this->cartOf(null, withItems: false);

        $response = $this->withCookie($this->cookie, $empty->token)
            ->post('/entrar', ['email' => 'ana@exemplo.pt', 'password' => self::PASSWORD]);

        $this->assertSame($mine->token, $response->getCookie($this->cookie)?->getValue());
    }

    public function test_signing_in_keeps_the_cart_the_browser_already_has_with_items(): void
    {
        $ana = $this->customer();
        $this->cartOf($ana, minutesAgo: 30);
        $visitor = $this->cartOf(null, minutesAgo: 2);

        $response = $this->withCookie($this->cookie, $visitor->token)
            ->post('/entrar', ['email' => 'ana@exemplo.pt', 'password' => self::PASSWORD]);

        $response->assertCookieMissing($this->cookie);
    }

    public function test_signing_in_never_takes_over_the_cart_of_another_account(): void
    {
        $ana = $this->customer();
        $mine = $this->cartOf($ana, minutesAgo: 30);
        // A sessao do Rui acabou por tempo, sem "Sair": o cookie ficou.
        $rui = User::factory()->create();
        $his = $this->cartOf($rui, minutesAgo: 2);

        $response = $this->withCookie($this->cookie, $his->token)
            ->post('/entrar', ['email' => 'ana@exemplo.pt', 'password' => self::PASSWORD]);

        $this->assertSame($mine->token, $response->getCookie($this->cookie)?->getValue());
        $this->assertSame($rui->id, $his->refresh()->user_id);
    }

    public function test_without_a_cart_of_her_own_the_other_account_cart_is_let_go(): void
    {
        $this->customer();
        $his = $this->cartOf(User::factory()->create(), minutesAgo: 2);

        $this->withCookie($this->cookie, $his->token)
            ->post('/entrar', ['email' => 'ana@exemplo.pt', 'password' => self::PASSWORD])
            ->assertCookieExpired($this->cookie);
    }

    public function test_signing_in_without_any_account_cart_sets_no_cookie(): void
    {
        $this->customer();

        $this->post('/entrar', ['email' => 'ana@exemplo.pt', 'password' => self::PASSWORD])
            ->assertCookieMissing($this->cookie);
    }

    public function test_a_session_ended_by_a_password_changed_elsewhere_also_lets_go_of_the_cart(): void
    {
        $ana = $this->customer();
        $this->post('/entrar', ['email' => 'ana@exemplo.pt', 'password' => self::PASSWORD]);
        $cart = $this->cartOf($ana);
        Auth::forgetGuards();

        $ana->forceFill(['password' => 'a-nova-dela'])->save();
        Auth::forgetGuards();

        $this->withCookie($this->cookie, $cart->token)->get('/carrinho')
            ->assertOk()
            ->assertCookieExpired($this->cookie);
        $this->assertGuest('customer');
        $this->assertSame($ana->id, $cart->refresh()->user_id);
    }

    public function test_a_disabled_account_is_signed_out_and_lets_go_of_the_cart(): void
    {
        $ana = $this->customer();
        $cart = $this->cartOf($ana);
        $ana->forceFill(['disabled_at' => now()])->save();

        $this->actingAs($ana, 'customer')->withCookie($this->cookie, $cart->token)->get('/conta')
            ->assertRedirect('/entrar')
            ->assertCookieExpired($this->cookie);
    }
}
