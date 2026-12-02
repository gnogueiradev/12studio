<?php

namespace Tests\Feature\Marketing;

use App\Automations\AbandonedCartAutomation;
use App\Email\EmailFamily;
use App\Email\Tracking\ClickTracking;
use App\Marketing\Attribution;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\EmailLink;
use App\Models\Newsletter;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\OrderService;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\CartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * A compra paga atribuida ao clique num email que a precedeu: pelo carrinho
 * (o mesmo browser) ou pelo mesmo email (outro aparelho), nos 7 dias antes
 * do pagamento, ficando o clique mais recente. Uma vez, so nas compras da
 * montra, e nunca a custa do pagamento.
 */
class AttributionTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    /** O email de quem compra no `pay()`. */
    private const BUYER = 'ana@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true, 'app.url' => 'http://localhost']);
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        app(ClickTracking::class)->enable();
        RateLimiter::clear('cart');
        RateLimiter::clear('checkout');
        RateLimiter::clear('email-links');
    }

    /** Um carrinho com um vaso a 15 € × 2 (30 €, sem portes). */
    private function cartWith(): Cart
    {
        $cart = Cart::factory()->create();
        $variant = Variant::factory()->for(Product::factory()->create(['name' => 'Vaso']))
            ->create(['price_cents' => 1500, 'size_label' => 'G']);
        CartItem::factory()->for($cart)->for($variant)->state(['qty' => 2])->create();

        return $cart;
    }

    /** Um link de um email da newsletter, para `$email`. */
    private function newsletterLink(string $email, ?Newsletter $newsletter = null): EmailLink
    {
        $newsletter ??= Newsletter::factory()->create(['subject' => 'Novidades de dezembro']);
        $outbound = OutboundEmail::factory()->create([
            'email' => $email,
            'family' => EmailFamily::MARKETING,
            'kind' => 'newsletter',
            'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'source_id' => $newsletter->id,
            'status' => OutboundEmail::STATUS_SENT,
        ]);

        return EmailLink::factory()->create(['outbound_email_id' => $outbound->id]);
    }

    /** Um link de um email do carrinho abandonado, para `$email`. */
    private function automationLink(string $email): EmailLink
    {
        $run = AutomationRun::factory()->create([
            'automation' => AbandonedCartAutomation::KEY,
            'email' => $email,
            'family' => EmailFamily::CUSTOMER,
        ]);
        $outbound = OutboundEmail::factory()->create([
            'email' => $email,
            'family' => EmailFamily::CUSTOMER,
            'kind' => 'abandoned_cart',
            'source_type' => OutboundEmail::SOURCE_AUTOMATION,
            'source_id' => $run->id,
            'automation_run_id' => $run->id,
            'status' => OutboundEmail::STATUS_SENT,
        ]);

        return EmailLink::factory()->create(['outbound_email_id' => $outbound->id]);
    }

    /** O clique a serio, no browser do carrinho (ou num sem carrinho). */
    private function click(EmailLink $link, ?Cart $cart = null): void
    {
        $request = $cart === null ? $this : $this->withCookie((string) config('shop.cart.cookie'), $cart->token);
        $request->get('/e/'.$link->token)->assertRedirect();
    }

    /** O "Pagar" a serio: o retrato e a sessao sao os que a producao escreve. */
    private function pay(Cart $cart, int $expectedTotalCents = 3000): Checkout
    {
        $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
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
                'expected_total_cents' => $expectedTotalCents,
            ])
            ->assertSessionHasNoErrors();

        return Checkout::query()->orderByDesc('id')->firstOrFail();
    }

    /**
     * O aviso do Stripe de que a sessao deste checkout foi paga. Com o
     * Multibanco: primeiro `completed` por pagar (a referencia), depois
     * `async_payment_succeeded`.
     *
     * @return array<string, mixed>
     */
    private function paidEvent(Checkout $checkout, string $type = 'checkout.session.completed', string $paymentStatus = 'paid'): array
    {
        $session = $this->stripe['sessions'][(string) $checkout->stripe_session_id];
        unset($session['request'], $session['url']);

        return [
            'id' => 'evt_'.Str::random(16),
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => [...$session, 'status' => 'complete', 'payment_status' => $paymentStatus, 'payment_intent' => 'pi_123']],
        ];
    }

    /**
     * Multibanco: o "Pagar" 6 dias depois do clique, a referencia logo, e o
     * pagamento `$laterHours` horas depois. A janela conta ate ao pagamento.
     */
    private function payByMultibanco(Cart $cart, EmailLink $link, int $laterHours): Order
    {
        $this->click($link, $cart);
        $this->travel(6)->days();

        $checkout = $this->pay($cart);
        $this->assertSame($link->id, $checkout->attribution['link_id'] ?? null);

        $this->send($this->paidEvent($checkout, paymentStatus: 'unpaid'))->assertNoContent();
        $this->assertNotSame('paid', $this->onlyOrder()->payment_status);

        $this->travel($laterHours)->hours();
        $this->send($this->paidEvent($checkout, 'checkout.session.async_payment_succeeded'))->assertNoContent();

        $order = $this->onlyOrder();
        $this->assertSame('paid', $order->payment_status);

        return $order;
    }

    /**
     * @param  array<string, mixed>  $event
     * @return TestResponse<Response>
     */
    private function send(array $event): TestResponse
    {
        $body = (string) json_encode($event);
        $timestamp = now()->getTimestamp();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", self::stripeWebhookSecret());

        return $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    private function onlyOrder(): Order
    {
        $this->assertSame(1, Order::query()->count());

        return Order::query()->firstOrFail();
    }

    private function assertAttributedTo(EmailLink $link, Order $order): void
    {
        $outbound = $link->outboundEmail;
        $this->assertNotNull($outbound);
        $this->assertSame($link->id, $order->attribution_link_id);
        $this->assertSame($outbound->source_type, $order->attribution_source_type);
        $this->assertSame($outbound->source_id, $order->attribution_source_id);
    }

    private function assertNotAttributed(Order $order): void
    {
        $this->assertNull($order->attribution_link_id);
        $this->assertNull($order->attribution_source_type);
        $this->assertNull($order->attribution_source_id);
    }

    public function test_a_cart_click_follows_to_the_checkout_and_the_paid_order(): void
    {
        $cart = $this->cartWith();
        // Outro endereco: so o carrinho a liga a esta compra (um email reencaminhado).
        $link = $this->newsletterLink('outra@example.com');

        $this->click($link, $cart);
        $this->travel(6)->days();

        $checkout = $this->pay($cart);
        $this->assertSame($link->id, $checkout->attribution['link_id'] ?? null);

        $this->send($this->paidEvent($checkout))->assertNoContent();

        $order = $this->onlyOrder();
        $this->assertSame('paid', $order->payment_status);
        $this->assertAttributedTo($link, $order);
        $this->assertSame('Novidades de dezembro', Attribution::label($order));
    }

    public function test_a_click_on_the_same_email_from_another_device_is_attributed(): void
    {
        // O mesmo endereco, escrito de outra maneira na caixa de saida.
        $link = $this->automationLink(' Ana@Example.com ');

        $this->click($link);
        $this->travel(2)->days();

        $this->send($this->paidEvent($this->pay($this->cartWith())))->assertNoContent();

        $order = $this->onlyOrder();
        $this->assertSame('paid', $order->payment_status);
        $this->assertAttributedTo($link, $order);
        $this->assertSame(OutboundEmail::SOURCE_AUTOMATION, $order->attribution_source_type);
        $this->assertSame('Carrinho abandonado', Attribution::label($order));
    }

    public function test_the_most_recent_click_wins(): void
    {
        $cart = $this->cartWith();
        $older = $this->newsletterLink('outra@example.com');
        $newer = $this->automationLink(self::BUYER);
        $stale = $this->newsletterLink(self::BUYER);

        $this->click($stale);
        $this->travel(1)->days();
        $this->click($older, $cart);
        $this->travel(2)->days();
        // Noutro aparelho, depois do clique no carrinho.
        $this->click($newer);
        $this->travel(1)->days();

        $this->send($this->paidEvent($this->pay($cart)))->assertNoContent();

        $this->assertAttributedTo($newer, $this->onlyOrder());
    }

    public function test_the_cart_click_wins_when_it_is_the_most_recent(): void
    {
        $cart = $this->cartWith();
        $byEmail = $this->newsletterLink(self::BUYER);
        $byCart = $this->newsletterLink('outra@example.com');

        $this->click($byEmail);
        $this->travel(1)->days();
        $this->click($byCart, $cart);
        $this->travel(1)->hours();

        $this->send($this->paidEvent($this->pay($cart)))->assertNoContent();

        $this->assertAttributedTo($byCart, $this->onlyOrder());
    }

    public function test_a_purchase_eight_days_after_the_click_is_not_attributed(): void
    {
        $cart = $this->cartWith();
        // Os dois caminhos: o carrinho e o mesmo email.
        $link = $this->newsletterLink(self::BUYER);

        $this->click($link, $cart);
        $this->travel(8)->days();

        $checkout = $this->pay($cart);
        $this->send($this->paidEvent($checkout))->assertNoContent();

        $order = $this->onlyOrder();
        $this->assertSame('paid', $order->payment_status);
        $this->assertNotAttributed($order);
        $this->assertNull(Attribution::label($order));
    }

    public function test_a_multibanco_payment_after_the_window_is_not_attributed(): void
    {
        // O "Pagar" ao dia 6 cai na janela, mas o pagamento chega ao dia 8.
        $order = $this->payByMultibanco($this->cartWith(), $this->newsletterLink(self::BUYER), laterHours: 48);

        $this->assertNotAttributed($order);
    }

    public function test_a_multibanco_payment_inside_the_window_is_attributed(): void
    {
        // O mesmo, com o pagamento ainda ao dia 6.
        $link = $this->newsletterLink(self::BUYER);
        $order = $this->payByMultibanco($this->cartWith(), $link, laterHours: 2);

        $this->assertAttributedTo($link, $order);
    }

    public function test_paying_twice_does_not_change_the_attribution(): void
    {
        $cart = $this->cartWith();
        $first = $this->newsletterLink(self::BUYER);
        $this->click($first, $cart);
        $this->travel(1)->hours();

        $event = $this->paidEvent($this->pay($cart));
        $this->send($event)->assertNoContent();
        $this->assertAttributedTo($first, $this->onlyOrder());

        // Um clique mais recente, depois do pagamento, e o mesmo aviso repetido.
        $this->travel(1)->hours();
        $later = $this->automationLink(self::BUYER);
        $this->click($later);
        $this->send($event)->assertNoContent();
        $this->send([...$event, 'id' => 'evt_'.Str::random(16)])->assertNoContent();

        $order = $this->onlyOrder();
        $this->assertAttributedTo($first, $order);

        // Nem chamando a atribuicao outra vez, com o pagamento a cair dentro da janela do novo.
        $order->forceFill(['paid_at' => now()])->save();
        Attribution::assign($order);
        $this->assertAttributedTo($first, $order->fresh() ?? $order);
    }

    public function test_manual_and_etsy_orders_are_not_attributed(): void
    {
        $link = $this->newsletterLink(self::BUYER);
        $this->click($link);
        $this->travel(1)->hours();

        $orders = app(OrderService::class);
        $admin = User::factory()->create();
        $manual = Order::factory()->channel('manual')->create(['email' => self::BUYER]);
        $etsy = Order::factory()->channel('etsy')->create(['email' => self::BUYER]);
        // Registada a mao no backoffice como "site": nao e uma compra da montra.
        $byHand = Order::factory()->channel('website')->create(['email' => self::BUYER, 'created_by_user_id' => $admin->id]);
        // O controlo: uma da montra, com o mesmo email, e atribuida.
        $shop = Order::factory()->channel('website')->create(['email' => self::BUYER]);

        foreach ([$manual, $etsy, $byHand, $shop] as $order) {
            $orders->setPaymentStatus($order, 'paid');
        }

        $this->assertNotAttributed($manual->fresh() ?? $manual);
        $this->assertNotAttributed($etsy->fresh() ?? $etsy);
        $this->assertNotAttributed($byHand->fresh() ?? $byHand);
        $this->assertAttributedTo($link, $shop->fresh() ?? $shop);
    }

    public function test_clearing_the_cart_after_payment_clears_its_attribution(): void
    {
        $cart = $this->cartWith();
        $link = $this->newsletterLink('outra@example.com');
        $this->click($link, $cart);
        $this->assertNotNull(DB::table('carts')->where('id', $cart->id)->value('attribution'));

        $this->send($this->paidEvent($this->pay($cart)))->assertNoContent();

        $this->assertNull(DB::table('carts')->where('id', $cart->id)->value('attribution'));
        $this->assertSame(0, $cart->items()->count());
        // A compra ficou com ela: veio pelo checkout.
        $this->assertAttributedTo($link, $this->onlyOrder());
    }

    public function test_clear_drops_the_attribution(): void
    {
        $cart = $this->cartWith();
        $this->click($this->newsletterLink('outra@example.com'), $cart);

        app(CartService::class)->clear($cart->fresh() ?? $cart);

        $this->assertNull(DB::table('carts')->where('id', $cart->id)->value('attribution'));
    }

    public function test_an_attribution_error_is_reported_and_the_payment_stands(): void
    {
        Exceptions::fake();
        $order = Order::factory()->channel('website')->create(['email' => self::BUYER]);
        Schema::drop('email_links');

        app(OrderService::class)->setPaymentStatus($order, 'paid');

        $order = $order->fresh() ?? $order;
        $this->assertSame('paid', $order->payment_status);
        $this->assertNotNull($order->paid_at);
        $this->assertNotAttributed($order);
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === "Atribuição da encomenda #{$order->id} falhou: QueryException");
    }

    public function test_the_label_is_null_when_the_source_is_gone(): void
    {
        $order = Order::factory()->paid()->channel('website')->create([
            'attribution_link_id' => 1,
            'attribution_source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'attribution_source_id' => 999,
        ]);
        $this->assertNull(Attribution::label($order));

        $run = AutomationRun::factory()->create(['automation' => 'ja-nao-existe']);
        $order->forceFill(['attribution_source_type' => OutboundEmail::SOURCE_AUTOMATION, 'attribution_source_id' => $run->id])->save();
        $this->assertNull(Attribution::label($order));

        $order->forceFill(['attribution_source_id' => 999_999])->save();
        $this->assertNull(Attribution::label($order));
    }
}
