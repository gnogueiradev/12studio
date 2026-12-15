<?php

namespace Tests\Feature\Stats;

use App\Customers\CustomerRegistrations;
use App\Customers\GoogleSignIn;
use App\Mail\CustomerRegistrationMail;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\Product;
use App\Models\SiteDailyCount;
use App\Models\User;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\CartService;
use App\Shop\CheckoutCompletion;
use App\Stats\DailyCounter;
use App\Stats\VisitStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Os degraus do funil contam-se no momento em que acontecem, so com a
 * contagem ligada: carrinho que nasce, checkout que abre (o primeiro do
 * carrinho), conta confirmada ou criada pelo Google, encomenda criada.
 */
class FunnelCountsTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        RateLimiter::clear('cart');
        RateLimiter::clear('checkout');
    }

    private function counted(string $metric): int
    {
        return (int) SiteDailyCount::query()->where('metric', $metric)->sum('count');
    }

    private function cartWith(): Cart
    {
        $variant = Variant::factory()->for(Product::factory()->create())->create(['price_cents' => 1500, 'size_label' => 'G']);
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->for($variant)->create(['qty' => 2]);

        return $cart;
    }

    /** @return TestResponse<Response> */
    private function pay(Cart $cart): TestResponse
    {
        return $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/finalizar')
            ->post('/finalizar/pagar', [
                'name' => 'Ana Silva',
                'email' => 'ana@example.com',
                'phone' => '912 345 678',
                'nif' => '123456789',
                'line1' => 'Rua das Flores 12',
                'line2' => '2.º esq.',
                'postal_code' => '1000-001',
                'city' => 'Lisboa',
                'terms' => '1',
                'expected_total_cents' => 3000,
            ]);
    }

    public function test_carrinho_conta_quando_nasce_e_nao_a_cada_linha(): void
    {
        app(VisitStats::class)->enableCounting();
        $variant = Variant::factory()->create();

        $cart = app(CartService::class)->add(null, $variant, 1, []);
        app(CartService::class)->add($cart, $variant, 1, []);
        app(CartService::class)->add($cart, Variant::factory()->create(), 1, []);

        $this->assertSame(1, $this->counted(DailyCounter::CART));
    }

    public function test_a_equipa_a_por_no_carrinho_nao_conta(): void
    {
        app(VisitStats::class)->enableCounting();
        $this->actingAs(User::factory()->admin()->create(), 'web');

        app(CartService::class)->add(null, Variant::factory()->create(), 1, []);

        $this->assertSame(0, $this->counted(DailyCounter::CART));
    }

    public function test_a_producao_a_pagar_nao_conta(): void
    {
        app(VisitStats::class)->enableCounting();
        $this->actingAs(User::factory()->production()->create(), 'web');

        $this->pay($this->cartWith())->assertSessionHasNoErrors();

        $this->assertSame(0, $this->counted(DailyCounter::CHECKOUT));
    }

    public function test_um_cliente_com_sessao_continua_a_contar(): void
    {
        app(VisitStats::class)->enableCounting();
        $this->actingAs(User::factory()->create(), 'customer');

        app(CartService::class)->add(null, Variant::factory()->create(), 1, []);

        $this->assertSame(1, $this->counted(DailyCounter::CART));
    }

    public function test_so_o_primeiro_checkout_do_carrinho_conta(): void
    {
        app(VisitStats::class)->enableCounting();
        $cart = $this->cartWith();

        $this->pay($cart)->assertSessionHasNoErrors();
        $this->pay($cart)->assertSessionHasNoErrors();

        $this->assertSame(2, Checkout::query()->count());
        $this->assertSame(1, $this->counted(DailyCounter::CHECKOUT));
    }

    public function test_conta_confirmada_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        app(CustomerRegistrations::class)->register('Ana Silva', 'ana@exemplo.pt', 'a-minha-palavra-passe', false);
        $mail = Mail::queued(CustomerRegistrationMail::class)->sole();
        preg_match('#/criar-conta/([A-Za-z0-9]{64})$#', $mail->url, $found);

        $this->assertSame(0, $this->counted(DailyCounter::ACCOUNT));

        $this->assertNotNull(app(CustomerRegistrations::class)->confirm($found[1], 'a-minha-palavra-passe'));

        $this->assertSame(1, $this->counted(DailyCounter::ACCOUNT));
    }

    public function test_entrar_com_google_cria_conta_e_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        $user = app(GoogleSignIn::class)->resolve('g-1', 'nova@exemplo.pt', true, 'Nova');

        $this->assertNotNull($user);
        $this->assertSame(1, $this->counted(DailyCounter::ACCOUNT));
    }

    public function test_entrar_com_google_numa_conta_existente_nao_conta(): void
    {
        app(VisitStats::class)->enableCounting();
        User::factory()->create(['email' => 'ana@exemplo.pt', 'google_id' => 'g-2']);

        $user = app(GoogleSignIn::class)->resolve('g-2', 'ana@exemplo.pt', true, 'Ana');

        $this->assertNotNull($user);
        $this->assertSame(0, $this->counted(DailyCounter::ACCOUNT));
    }

    public function test_encomenda_criada_pelo_checkout_conta_uma_vez(): void
    {
        app(VisitStats::class)->enableCounting();
        $this->pay($this->cartWith())->assertSessionHasNoErrors();
        $checkout = Checkout::query()->firstOrFail();

        $first = app(CheckoutCompletion::class)->orderFor($checkout, true);
        $second = app(CheckoutCompletion::class)->orderFor($checkout, true);

        $this->assertNotNull($first);
        $this->assertTrue($first->is($second));
        $this->assertSame(1, $this->counted(DailyCounter::ORDER));
    }

    public function test_encomenda_por_pagar_conta(): void
    {
        app(VisitStats::class)->enableCounting();
        $this->pay($this->cartWith())->assertSessionHasNoErrors();

        $order = app(CheckoutCompletion::class)->orderFor(Checkout::query()->firstOrFail(), true, false);

        $this->assertNotNull($order);
        $this->assertSame(1, $this->counted(DailyCounter::ORDER));
    }

    public function test_encomenda_que_nasce_cancelada_nao_conta(): void
    {
        app(VisitStats::class)->enableCounting();
        $this->pay($this->cartWith())->assertSessionHasNoErrors();
        $checkout = Checkout::query()->firstOrFail();
        $checkout->forceFill(['payment_failed_at' => now()])->save();

        $order = app(CheckoutCompletion::class)->orderFor($checkout, true, false);

        $this->assertSame('cancelled', $order?->status);
        $this->assertSame(0, $this->counted(DailyCounter::ORDER));
    }

    public function test_google_a_ligar_um_cliente_sombra_conta_uma_vez(): void
    {
        app(VisitStats::class)->enableCounting();
        User::factory()->unverified()->create(['email' => 'ana@exemplo.pt']);

        app(GoogleSignIn::class)->resolve('g-4', 'ana@exemplo.pt', true, 'Ana');
        app(GoogleSignIn::class)->resolve('g-4', 'ana@exemplo.pt', true, 'Ana');

        $this->assertSame(1, $this->counted(DailyCounter::ACCOUNT));
    }

    public function test_com_a_contagem_desligada_nada_disto_escreve(): void
    {
        $variant = Variant::factory()->create();
        app(CartService::class)->add(null, $variant, 1, []);
        app(GoogleSignIn::class)->resolve('g-3', 'outra@exemplo.pt', true, 'Outra');

        app(CustomerRegistrations::class)->register('Ana Silva', 'ana@exemplo.pt', 'a-minha-palavra-passe', false);
        $mail = Mail::queued(CustomerRegistrationMail::class)->sole();
        preg_match('#/criar-conta/([A-Za-z0-9]{64})$#', $mail->url, $found);
        $this->assertNotNull(app(CustomerRegistrations::class)->confirm($found[1], 'a-minha-palavra-passe'));

        $this->pay($this->cartWith())->assertSessionHasNoErrors();
        app(CheckoutCompletion::class)->orderFor(Checkout::query()->firstOrFail(), true);

        $this->assertSame(0, SiteDailyCount::query()->count());
    }
}
