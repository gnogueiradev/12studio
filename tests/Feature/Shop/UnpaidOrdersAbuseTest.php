<?php

namespace Tests\Feature\Shop;

use App\Mail\OrderConfirmationMail;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\CheckoutService;
use App\Shop\MultibancoPolicy;
use App\Stripe\StripeClient;
use App\Support\ClientIp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Alerts\FakesDiscord;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-12-10 (pagamentos): as encomendas por pagar
 * (Multibanco) prendiam o stock da loja inteira, multiplicavam-se por uma
 * /48 de IPv6, mandavam emails e criavam contas a terceiros, e o teto de
 * cinco por IP era nove. Estes testes afirmam o comportamento corrigido.
 */
class UnpaidOrdersAbuseTest extends TestCase
{
    use FakesDiscord;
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

    /** Um carrinho com uma variante com stock por quantidade pedida. */
    private function cartWith(int ...$quantities): Cart
    {
        $cart = Cart::factory()->create();

        foreach ($quantities as $qty) {
            $variant = Variant::factory()->for(Product::factory()->create())->stock(20)->create(['price_cents' => 3000]);
            CartItem::factory()->for($cart)->for($variant)->state(['qty' => $qty])->create();
        }

        return $cart;
    }

    /**
     * @param  array<string, string>  $overrides
     * @return TestResponse<Response>
     */
    private function pay(Cart $cart, int $expected, string $email = 'ana@example.com', string $ip = '127.0.0.1', array $overrides = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/finalizar')
            ->post('/finalizar/pagar', [
                'name' => 'Ana Silva',
                'email' => $email,
                'phone' => '912 345 678',
                'line1' => 'Rua X 1',
                'postal_code' => '1000-001',
                'city' => 'Lisboa',
                'terms' => '1',
                'expected_total_cents' => $expected,
                ...$overrides,
            ]);
    }

    private function paid(Cart $cart, int $expected, string $email = 'ana@example.com', string $ip = '127.0.0.1'): Checkout
    {
        $this->pay($cart, $expected, $email, $ip)->assertSessionHasNoErrors();

        return Checkout::query()->orderByDesc('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function sessionRequest(Checkout $checkout): array
    {
        return $this->stripe['sessions'][(string) $checkout->stripe_session_id]['request'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function event(Checkout $checkout, string $type, array $overrides = []): void
    {
        $session = $this->stripe['sessions'][(string) $checkout->stripe_session_id];
        unset($session['request'], $session['url']);
        $event = ['id' => 'evt_'.Str::random(16), 'object' => 'event', 'type' => $type,
            'data' => ['object' => [...$session, 'status' => 'complete', ...$overrides]]];

        $body = (string) json_encode($event);
        $t = now()->getTimestamp();
        $sig = hash_hmac('sha256', "{$t}.{$body}", self::stripeWebhookSecret());

        $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$t},v1={$sig}",
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertNoContent();
    }

    /** O cliente escolheu o Multibanco: a referencia foi gerada, nada foi pago. */
    private function multibancoGenerated(Checkout $checkout, string $intent): void
    {
        $this->stripePaymentIntent($intent, [
            'status' => 'requires_action',
            'next_action' => ['type' => 'multibanco_display_details', 'multibanco_display_details' => [
                'entity' => '12345', 'reference' => '123456789',
                'expires_at' => now()->addDays(7)->getTimestamp(), 'hosted_voucher_url' => null,
            ]],
        ]);

        $this->event($checkout, 'checkout.session.completed', ['payment_status' => 'unpaid', 'payment_intent' => $intent]);
    }

    public function test_more_than_three_units_of_a_stocked_variant_leave_multibanco_out(): void
    {
        // Antes: 30 linhas x 20 unidades por Multibanco esgotavam a loja (e a
        // Etsy) por uns 8 dias sem pagar nada. Decisao do dono: ate 3 por
        // variante com stock; acima, so os pagamentos imediatos.
        $big = $this->cartWith(20, 20, 20);

        $this->withCookie((string) config('shop.cart.cookie'), $big->token)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('multibanco_notice', trans('store.checkout.multibanco_off.units', ['max' => 3])));

        $checkout = $this->paid($big, 3 * 20 * 3000);

        $this->assertFalse($checkout->multibanco);
        $this->assertSame(['multibanco'], $this->sessionRequest($checkout)['excluded_payment_method_types']);
        // O cartao e o MB WAY continuam: a sessao nao leva uma lista fechada.
        $this->assertArrayNotHasKey('payment_method_types', $this->sessionRequest($checkout));

        $small = $this->cartWith(3, 1);

        $this->withCookie((string) config('shop.cart.cookie'), $small->token)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('multibanco_notice', null));

        $checkout = $this->paid($small, 4 * 3000);

        $this->assertTrue($checkout->multibanco);
        $this->assertArrayNotHasKey('excluded_payment_method_types', $this->sessionRequest($checkout));
    }

    public function test_the_same_variant_on_several_lines_adds_up(): void
    {
        $this->assertSame(MultibancoPolicy::UNITS, app(MultibancoPolicy::class)->refusal([
            ['variant_id' => 7, 'qty' => 2, 'fulfillment_mode' => 'in_stock'],
            ['variant_id' => 7, 'qty' => 2, 'fulfillment_mode' => 'in_stock'],
        ], null, null, null));

        // Feito por encomenda nao prende stock.
        $this->assertNull(app(MultibancoPolicy::class)->refusal([
            ['variant_id' => 8, 'qty' => 20, 'fulfillment_mode' => 'made_to_order'],
        ], null, null, null));
    }

    public function test_the_shop_wide_cap_of_unpaid_orders_turns_multibanco_off(): void
    {
        config(['shop.multibanco.max_unpaid_orders' => 2]);

        foreach (range(1, 2) as $i) {
            $order = Order::factory()->create(['sales_channel' => 'website', 'status' => 'pending_payment', 'payment_status' => 'pending']);
            Checkout::factory()->create(['order_id' => $order->id, 'status' => 'completed', 'ip_hash' => "outro-{$i}"]);
        }

        $cart = $this->cartWith(1);

        $this->withCookie((string) config('shop.cart.cookie'), $cart->token)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('multibanco_notice', trans('store.checkout.multibanco_off.shop')));

        $checkout = $this->paid($cart, 3000);

        $this->assertSame(['multibanco'], $this->sessionRequest($checkout)['excluded_payment_method_types']);
    }

    public function test_the_unpaid_cap_of_five_is_five(): void
    {
        // Antes: abrir 9 sessoes primeiro e so depois gerar o Multibanco em
        // todas dava 9 encomendas por pagar. Agora so as primeiras 5 sessoes
        // oferecem o Multibanco; as outras abrem so com o cartao e o MB WAY.
        $checkouts = [];

        foreach (range(1, 9) as $n) {
            RateLimiter::clear('checkout');
            $checkouts[] = $this->paid($this->cartWith(1), 3000, "c{$n}@example.com");
        }

        $offered = array_map(fn (Checkout $checkout): bool => $checkout->multibanco === true, $checkouts);

        $this->assertSame([true, true, true, true, true, false, false, false, false], $offered);

        foreach (array_slice($checkouts, 5) as $checkout) {
            $this->assertSame(['multibanco'], $this->sessionRequest($checkout)['excluded_payment_method_types']);
        }
    }

    public function test_a_48_counts_as_one_buyer_with_a_wider_cap(): void
    {
        // Antes: cada /64 de uma /48 tinha os seus cinco por pagar.
        foreach (range(1, CheckoutService::MAX_UNPAID_PER_WIDE) as $i) {
            $order = Order::factory()->create(['sales_channel' => 'website', 'status' => 'pending_payment', 'payment_status' => 'pending']);
            Checkout::factory()->create([
                'order_id' => $order->id,
                'status' => 'completed',
                'ip_hash' => CheckoutService::ipHash(ClientIp::keyFor("2001:db8:aa:{$i}::1")),
                'ip_wide_hash' => CheckoutService::ipHash(ClientIp::wideKeyFor("2001:db8:aa:{$i}::1")),
            ]);
        }

        $this->pay($this->cartWith(1), 3000, ip: '2001:db8:aa:ffff::1')
            ->assertSessionHasErrors(['cart' => trans('store.checkout.errors.pending_limit')]);

        // Outra /48 e outro comprador.
        $this->pay($this->cartWith(1), 3000, ip: '2001:db8:bb:1::1')->assertSessionHasNoErrors();

        $this->assertSame(
            CheckoutService::ipHash('2001:db8:bb::/48'),
            Checkout::query()->latest('id')->value('ip_wide_hash'),
        );
    }

    public function test_the_request_limits_also_count_the_48(): void
    {
        $cart = $this->cartWith(1);

        // Dez por minuto por /64; quarenta por minuto pela /48 inteira.
        foreach (range(1, 4) as $net) {
            foreach (range(1, 10) as $i) {
                $this->withServerVariables(['REMOTE_ADDR' => "2001:db8:cc:{$net}::{$i}"])
                    ->withCookie((string) config('shop.cart.cookie'), $cart->token)
                    ->from('/carrinho')->post('/carrinho/codigo', ['promo_code' => 'ADIVINHA'.$net.$i])
                    ->assertRedirect();
            }
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:cc:5::1'])
            ->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/carrinho')->post('/carrinho/codigo', ['promo_code' => 'OUTRO'])
            ->assertTooManyRequests();

        // Outra /48 e outro cliente.
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:dd:1::1'])
            ->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/carrinho')->post('/carrinho/codigo', ['promo_code' => 'OUTRO'])
            ->assertRedirect();
    }

    public function test_an_unpaid_order_creates_no_account_and_one_inbox_gets_at_most_two(): void
    {
        // Antes: cada Multibanco gerado com o email de um terceiro criava-lhe
        // uma conta e mandava-lhe a confirmacao (com o nome que o atacante
        // escreveu), depois o aviso de expirar e o de cancelada.
        $checkouts = [];

        foreach (['vitima+1@example.org', 'vitima+2@example.org', 'VITIMA+3@example.org'] as $n => $email) {
            RateLimiter::clear('checkout');
            $checkouts[$n] = $this->paid($this->cartWith(1), 3000, $email);
            $this->multibancoGenerated($checkouts[$n], "pi_mb_{$n}");
        }

        $orders = Order::query()->orderBy('id')->get();
        $this->assertCount(3, $orders);
        $this->assertSame([false, false, true], $orders->map(fn (Order $order): bool => $order->mail_muted)->all());
        Mail::assertQueued(OrderConfirmationMail::class, 2);
        $this->assertSame(0, User::query()->count());
        $this->assertNull($orders[0]->user_id);

        // Paga, a encomenda calada recebe a confirmacao e a conta nasce.
        $this->event($checkouts[2], 'checkout.session.async_payment_succeeded', ['payment_status' => 'paid', 'payment_intent' => 'pi_mb_2']);

        $third = $orders[2]->fresh();
        $this->assertSame('paid', $third?->payment_status);
        $this->assertFalse($third->mail_muted);
        Mail::assertQueued(OrderConfirmationMail::class, 3);
        $this->assertSame(User::query()->where('email', 'vitima+3@example.org')->value('id'), $third->user_id);
    }

    public function test_a_card_payment_still_creates_the_account(): void
    {
        $checkout = $this->paid($this->cartWith(1), 3000, 'ana@example.com');

        $this->event($checkout, 'checkout.session.completed', ['payment_status' => 'paid', 'payment_intent' => 'pi_card']);

        $order = Order::query()->sole();
        $this->assertSame(User::query()->where('email', 'ana@example.com')->value('id'), $order->user_id);
        Mail::assertQueued(OrderConfirmationMail::class, 1);
    }

    public function test_a_failure_that_arrives_first_cancels_the_order_at_birth(): void
    {
        // Antes: o `failed` antes do `completed` deixava a encomenda por
        // pagar sem referencia, 14 dias com o stock e o codigo presos.
        PromoCode::factory()->create(['code' => 'DEZ', 'value' => 1000, 'max_uses' => 1]);
        $cart = $this->cartWith(2);
        $cart->update(['promo_code' => 'DEZ']);
        $variant = $cart->items()->firstOrFail()->variant;

        $checkout = $this->paid($cart, 2 * 3000 - 1000);

        $this->event($checkout, 'checkout.session.async_payment_failed', ['payment_status' => 'unpaid']);
        $this->assertNotNull($checkout->fresh()?->payment_failed_at);
        $this->assertSame(0, Order::query()->count());

        $this->multibancoGenerated($checkout, 'pi_late');

        $order = Order::query()->sole();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame(20, $variant->fresh()?->available_stock);
        Mail::assertNotQueued(OrderConfirmationMail::class);

        // O codigo volta a servir.
        RateLimiter::clear('checkout');
        $other = $this->cartWith(2);
        $other->update(['promo_code' => 'DEZ']);
        $this->pay($other, 2 * 3000 - 1000, 'rui@example.com')->assertSessionHasNoErrors();
    }

    public function test_the_promo_lock_is_free_while_stripe_is_called(): void
    {
        // Antes: o cadeado do codigo ficava preso durante os pedidos ao
        // Stripe, e um "Pagar" repetido bloqueava um codigo publico aos outros.
        PromoCode::factory()->create(['code' => 'LIMITADO', 'value' => 500, 'max_uses' => 100]);
        $cart = $this->cartWith(1);
        $cart->update(['promo_code' => 'LIMITADO']);

        $this->app->instance(StripeClient::class, new class extends StripeClient
        {
            public function post(string $path, array $data = [], ?string $idempotencyKey = null): array
            {
                if ($path === 'checkout/sessions') {
                    $lock = Cache::lock('shop-promo:LIMITADO', 5);

                    if (! $lock->get()) {
                        throw new RuntimeException('O cadeado do codigo estava preso durante o pedido ao Stripe.');
                    }

                    $lock->release();
                }

                return parent::post($path, $data, $idempotencyKey);
            }
        });

        $this->pay($cart, 2500)->assertSessionHasNoErrors();
        $this->assertSame(1, Checkout::query()->where('status', 'open')->count());
    }

    public function test_one_welcome_code_per_address_or_phone(): void
    {
        // Um dominio catch-all dava um codigo de boas-vindas por endereco.
        $first = PromoCode::factory()->create(['code' => 'BEMVINDO-AAAA', 'channel' => PromoCode::CHANNEL_WELCOME, 'email' => 'a@catch.example', 'value' => 500, 'max_uses' => 1, 'single_use_per_email' => true]);
        PromoCode::factory()->create(['code' => 'BEMVINDO-BBBB', 'channel' => PromoCode::CHANNEL_WELCOME, 'email' => 'b@catch.example', 'value' => 500, 'max_uses' => 1, 'single_use_per_email' => true]);

        Order::factory()->paid()->create([
            'sales_channel' => 'website',
            'promo_code_id' => $first->id,
            'phone' => '+351 912 345 678',
            'shipping_address' => ['name' => 'A', 'line1' => 'Rua X, 1', 'line2' => null, 'postalCode' => '1000-001', 'city' => 'Lisboa', 'country' => 'PT', 'phone' => '+351 912 345 678'],
        ]);

        $this->actingAs(User::factory()->create(['email' => 'b@catch.example']), 'customer');
        $cart = $this->cartWith(1);
        $cart->update(['promo_code' => 'BEMVINDO-BBBB']);

        // O mesmo telemovel noutra morada.
        $this->pay($cart, 3000 - 500, 'b@catch.example', overrides: ['line1' => 'Avenida Y 9', 'postal_code' => '4000-001', 'city' => 'Porto'])
            ->assertSessionHasErrors(['promo_code' => trans('store.checkout.errors.welcome_used')]);

        // A mesma morada, escrita de outra maneira, com outro telemovel.
        $this->pay($cart, 3000 - 500, 'b@catch.example', overrides: ['line1' => 'rua x 1', 'phone' => '936 000 111'])
            ->assertSessionHasErrors(['promo_code' => trans('store.checkout.errors.welcome_used')]);

        $this->assertSame(0, Checkout::query()->count());

        // Outra casa e outro telemovel: serve.
        $this->pay($cart, 3000 - 500, 'b@catch.example', overrides: ['line1' => 'Avenida Y 9', 'postal_code' => '4000-001', 'city' => 'Porto', 'phone' => '936 000 111'])
            ->assertSessionHasNoErrors();
    }
}
