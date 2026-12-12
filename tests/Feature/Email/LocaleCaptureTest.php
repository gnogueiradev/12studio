<?php

namespace Tests\Feature\Email;

use App\Automations\Automations;
use App\Automations\BackInStockAutomation;
use App\Customers\LoginLinkBrowser;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\CustomerLoginToken;
use App\Models\NewsletterSubscription;
use App\Models\NotifySubscription;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\StockAlert;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\Subscriptions;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * A lingua da montra fica guardada em quem da o email, e so nos pedidos da
 * montra: o que corre sem pedido (a linha de comandos) nao grava nenhuma.
 */
class LocaleCaptureTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'access.store_open' => true,
            'app.url' => 'http://localhost',
            'services.google.client_id' => 'id-de-teste.apps.googleusercontent.com',
            'services.google.client_secret' => 'segredo-de-teste',
        ]);
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        app(Automations::class)->enable(BackInStockAutomation::KEY, null);
        RateLimiter::clear('cart');
        RateLimiter::clear('checkout');
    }

    private function cartWith(): Cart
    {
        $cart = Cart::factory()->create();
        $variant = Variant::factory()->for(Product::factory()->create(['name' => 'Vaso']))
            ->create(['price_cents' => 1500, 'size_label' => 'G']);
        CartItem::factory()->for($cart)->for($variant)->state(['qty' => 2])->create();

        return $cart;
    }

    /** O "Pagar" a serio, no prefixo de `$locale`. */
    private function pay(Cart $cart, string $prefix, string $email = 'ana@example.com'): Checkout
    {
        $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from($prefix.'/finalizar')
            ->post($prefix.'/finalizar/pagar', [
                'name' => 'Ana Silva',
                'email' => $email,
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

    /** O aviso do Stripe de que a sessao deste checkout foi paga. */
    private function webhook(Checkout $checkout): TestResponse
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

    public function test_checkout_in_english_stores_en_on_the_order_and_the_user(): void
    {
        $checkout = $this->pay($this->cartWith(), '/en');
        $this->assertSame('en', $checkout->locale);

        $this->webhook($checkout)->assertNoContent();

        $order = Order::query()->sole();
        $this->assertSame('en', $order->locale);
        $this->assertSame('en', User::query()->where('email', 'ana@example.com')->sole()->locale);
    }

    public function test_checkout_without_prefix_stores_the_default_locale(): void
    {
        $this->webhook($this->pay($this->cartWith(), ''))->assertNoContent();

        $this->assertSame('pt', Order::query()->sole()->locale);
    }

    public function test_signed_in_checkout_updates_the_account_locale_when_payment_starts(): void
    {
        $account = User::factory()->create(['email' => 'ana@example.com', 'locale' => 'pt']);
        $this->actingAs($account, 'customer');

        $this->pay($this->cartWith(), '/fr');

        $this->assertSame('fr', $account->refresh()->locale);
    }

    public function test_a_guest_purchase_never_changes_an_existing_account(): void
    {
        // O email de quem compra sem entrar nao esta provado.
        $account = User::factory()->create(['email' => 'ana@example.com', 'locale' => 'pt']);

        $this->webhook($this->pay($this->cartWith(), '/en'))->assertNoContent();

        $this->assertSame('pt', $account->refresh()->locale);
        $this->assertSame('en', Order::query()->sole()->locale);
    }

    /** @return array<string, mixed> */
    private function signup(string $email = 'ana@exemplo.pt'): array
    {
        return [
            'email' => $email,
            'consent' => true,
            'website' => '',
            'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
        ];
    }

    public function test_newsletter_signup_in_spanish_stores_es(): void
    {
        $this->from('/es')->post('/es/newsletter', $this->signup())->assertRedirect();

        $this->assertSame('es', NewsletterSubscription::query()->sole()->locale);
    }

    public function test_newsletter_signup_without_prefix_stores_the_default_locale(): void
    {
        $this->from('/')->post('/newsletter', $this->signup())->assertRedirect();

        $this->assertSame('pt', NewsletterSubscription::query()->sole()->locale);
    }

    public function test_signing_up_again_in_another_language_keeps_the_new_one(): void
    {
        $this->travel(-1)->hours();
        $this->from('/es')->post('/es/newsletter', $this->signup())->assertRedirect();
        $this->travel(1)->hours();

        $this->from('/fr')->post('/fr/newsletter', $this->signup())->assertRedirect();

        $this->assertSame('fr', NewsletterSubscription::query()->sole()->locale);
    }

    public function test_confirming_the_subscription_in_a_language_stores_it(): void
    {
        $subscriptions = app(Subscriptions::class);
        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER, null, null, 'es');
        $token = Str::random(64);
        NewsletterSubscription::query()->update(['confirmation_token_hash' => hash('sha256', $token)]);

        $this->post("/en/newsletter/confirmar/{$token}")->assertOk();

        $subscription = NewsletterSubscription::query()->sole();
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);
        $this->assertSame('en', $subscription->locale);
    }

    public function test_stock_alert_and_waitlist_store_the_request_locale(): void
    {
        $product = Product::factory()->create(['name' => 'Vaso', 'slug' => 'vaso']);
        Variant::factory()->for($product)->isDefault()->create(['stock' => 3, 'color_id' => null]);
        $soldOut = Variant::factory()->for($product)->create(['stock' => 0, 'color_id' => null]);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->from('/es/produtos/vaso')
            ->post("/es/avisar-stock/{$soldOut->id}", ['email' => 'ana@exemplo.pt'])
            ->assertRedirect();

        $this->assertSame('es', StockAlert::query()->sole()->locale);

        // A landing "em breve" nao tem prefixo: vale a lingua do pedido.
        $this->app->setLocale('fr');
        $this->post('/avisar', ['email' => 'rui@exemplo.pt'])->assertRedirect();

        $this->assertSame('fr', NotifySubscription::query()->sole()->locale);
    }

    public function test_asking_for_a_stock_alert_again_in_another_language_keeps_the_new_one(): void
    {
        $product = Product::factory()->create(['name' => 'Vaso', 'slug' => 'vaso']);
        Variant::factory()->for($product)->isDefault()->create(['stock' => 3, 'color_id' => null]);
        $soldOut = Variant::factory()->for($product)->create(['stock' => 0, 'color_id' => null]);

        foreach (['/es', '/en'] as $i => $prefix) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.($i + 1)])
                ->from($prefix.'/produtos/vaso')
                ->post("{$prefix}/avisar-stock/{$soldOut->id}", ['email' => 'ana@exemplo.pt'])
                ->assertRedirect();
        }

        $this->assertSame('en', StockAlert::query()->sole()->locale);
    }

    public function test_login_by_link_in_french_updates_the_user_locale(): void
    {
        $user = User::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'pt']);
        $token = Str::random(64);
        CustomerLoginToken::query()->create([
            'email' => 'ana@exemplo.pt',
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(20),
        ]);
        $this->withCookie(LoginLinkBrowser::COOKIE, (string) PromoCode::normalizeEmail('ana@exemplo.pt'));

        $this->from("/fr/entrar/{$token}")->post("/fr/entrar/{$token}/confirmar", ['password' => 'nova-palavra-passe', 'password_confirmation' => 'nova-palavra-passe']);

        $this->assertSame('fr', $user->refresh()->locale);
    }

    public function test_login_by_link_creates_a_new_account_with_the_request_locale(): void
    {
        $token = Str::random(64);
        CustomerLoginToken::query()->create([
            'email' => 'nova@exemplo.pt',
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(20),
        ]);
        $this->withCookie(LoginLinkBrowser::COOKIE, 'nova@exemplo.pt');

        $this->from("/en/entrar/{$token}")->post("/en/entrar/{$token}/confirmar", ['password' => 'nova-palavra-passe', 'password_confirmation' => 'nova-palavra-passe']);

        $this->assertSame('en', User::query()->where('email', 'nova@exemplo.pt')->sole()->locale);
    }

    public function test_google_login_uses_the_locale_the_session_kept_for_the_round_trip(): void
    {
        Socialite::fake('google', (new GoogleUser)
            ->setRaw(['sub' => 'g-1', 'email' => 'ana@exemplo.pt', 'email_verified' => true, 'name' => 'Ana'])
            ->map(['id' => 'g-1', 'email' => 'ana@exemplo.pt', 'name' => 'Ana']));

        $this->withSession(['google_login' => ['newsletter' => true, 'locale' => 'es', 'return_to' => null]])
            ->get('/entrar/google/retorno')
            ->assertRedirect();

        $this->assertSame('es', User::query()->where('email', 'ana@exemplo.pt')->sole()->locale);
        $this->assertSame('es', NewsletterSubscription::query()->sole()->locale);
    }

    public function test_a_cli_invite_stores_no_locale(): void
    {
        NotifySubscription::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'es']);

        $this->artisan('newsletter:invite-waitlist')->assertSuccessful();

        $subscription = NewsletterSubscription::query()->sole();
        $this->assertNull($subscription->locale);
    }

    public function test_the_subscriptions_service_without_a_locale_never_touches_a_stored_one(): void
    {
        $subscriptions = app(Subscriptions::class);
        $subscriptions->subscribeVerified('ana@exemplo.pt', NewsletterSubscription::SOURCE_ACCOUNT, null, null, 'es');
        $subscriptions->subscribeVerified('ana@exemplo.pt', NewsletterSubscription::SOURCE_ACCOUNT);

        $this->assertSame('es', NewsletterSubscription::query()->sole()->locale);
    }
}
