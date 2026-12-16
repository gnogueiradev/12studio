<?php

namespace Tests\Feature\Newsletter;

use App\Mail\NewsletterConfirmationMail;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CartReminderConsent;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\CheckoutSignup;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\CartEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * A caixa de novidades, ofertas e lembretes do passo 1: segue do carrinho
 * para o checkout no "Pagar" e, so depois de pagar, inscreve o email da
 * encomenda na newsletter. Com a sessao iniciada e o email da conta, fica
 * confirmado logo; senao sai o email de confirmacao.
 */
class CheckoutSignupTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        Cache::flush();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        RateLimiter::clear('cart');
        RateLimiter::clear('checkout');
        RateLimiter::clear('checkout-email');
    }

    /** Um carrinho com um vaso grande a 15 € × 2. */
    private function cartWith(): Cart
    {
        $cart = Cart::factory()->create();
        $variant = Variant::factory()->for(Product::factory()->create(['name' => 'Vaso']))->create(['price_cents' => 1500, 'size_label' => 'G']);
        CartItem::factory()->for($cart)->for($variant)->state(['qty' => 2])->create();

        return $cart;
    }

    /**
     * O passo 1: o email e o estado da caixa.
     *
     * @param  array<string, mixed>  $extra
     */
    private function step1(Cart $cart, ?bool $box, string $email = 'ana@exemplo.pt', array $extra = []): void
    {
        $data = ['email' => $email, ...$extra];

        if ($box !== null) {
            $data['reminder'] = $box;
        }

        $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/finalizar')
            ->post('/finalizar/email', $data)
            ->assertSessionHasNoErrors();
    }

    /**
     * O "Pagar".
     *
     * @param  array<string, mixed>  $overrides
     */
    private function pay(Cart $cart, string $email = 'ana@exemplo.pt', array $overrides = []): Checkout
    {
        $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->from('/finalizar')
            ->post('/finalizar/pagar', [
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
                ...$overrides,
            ])
            ->assertSessionHasNoErrors();

        return Checkout::query()->orderByDesc('id')->firstOrFail();
    }

    /**
     * O passo 1 com a caixa como vier, o "Pagar" e o aviso do Stripe.
     */
    private function buy(?bool $box, string $email = 'ana@exemplo.pt'): Order
    {
        $cart = $this->cartWith();
        $this->step1($cart, $box, $email);

        return $this->complete($this->pay($cart, $email));
    }

    /**
     * O Stripe avisa que a sessao deste checkout ficou completa.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function complete(Checkout $checkout, array $overrides = [], string $type = 'checkout.session.completed'): Order
    {
        $session = $this->stripe['sessions'][(string) $checkout->stripe_session_id];
        unset($session['request'], $session['url']);
        $session = [...$session, 'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_123', ...$overrides];

        $this->stripePaymentIntent('pi_123', ['latest_charge' => ['payment_method_details' => ['type' => 'card']]]);
        $this->send(['id' => 'evt_'.Str::random(16), 'object' => 'event', 'type' => $type, 'data' => ['object' => $session]])
            ->assertNoContent();

        return Order::query()->latest('id')->firstOrFail();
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

    public function test_visitante_com_a_caixa_recebe_o_email_de_confirmacao_depois_de_pagar(): void
    {
        $cart = $this->cartWith();
        $this->step1($cart, true);
        $checkout = $this->pay($cart);

        // Antes de pagar, nada.
        Mail::assertNotQueued(NewsletterConfirmationMail::class);
        $this->assertSame(0, NewsletterSubscription::query()->count());

        $this->complete($checkout);

        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
        $subscription = NewsletterSubscription::query()->sole();
        $this->assertSame('ana@exemplo.pt', $subscription->email);
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $subscription->status);
        $this->assertSame(NewsletterSubscription::SOURCE_CHECKOUT, $subscription->source);
        $this->assertSame('checkout', NewsletterSubscription::SOURCE_CHECKOUT);
        $this->assertSame(NewsletterTopics::ALL, $subscription->topics);
    }

    public function test_o_multibanco_pago_mais_tarde_inscreve_so_quando_chega_o_pagamento(): void
    {
        $cart = $this->cartWith();
        $this->step1($cart, true);
        $checkout = $this->pay($cart);

        // A referencia gerada: a encomenda nasce por pagar.
        $this->complete($checkout, ['payment_status' => 'unpaid']);

        Mail::assertNotQueued(NewsletterConfirmationMail::class);
        $this->assertSame(0, NewsletterSubscription::query()->count());

        $this->complete($checkout, [], 'checkout.session.async_payment_succeeded');

        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, NewsletterSubscription::query()->sole()->status);
    }

    public function test_cliente_com_sessao_e_o_email_da_conta_fica_inscrito_sem_confirmacao_e_volta_a_aceitar_ofertas(): void
    {
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => now()->subMonth()]);
        $this->actingAs($customer, 'customer');

        $this->buy(true);

        $subscription = NewsletterSubscription::query()->sole();
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);
        $this->assertSame(NewsletterSubscription::SOURCE_CHECKOUT, $subscription->source);
        $this->assertSame($customer->id, $subscription->user_id);
        $this->assertSame(NewsletterTopics::ALL, $subscription->topics);
        $this->assertNull($customer->refresh()->marketing_opt_out_at);
        Mail::assertNotQueued(NewsletterConfirmationMail::class);
    }

    public function test_cliente_com_sessao_mas_outro_email_na_compra_recebe_confirmacao_e_a_conta_nao_muda(): void
    {
        $refusedAt = now()->subMonth()->startOfSecond();
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => $refusedAt]);
        $this->actingAs($customer, 'customer');

        $cart = $this->cartWith();
        $this->step1($cart, true);
        $checkout = $this->pay($cart);

        // Entre o "Pagar" e o pagamento, a conta mudou de email: o da
        // encomenda ja nao e o da conta.
        $customer->forceFill(['email' => 'nova@exemplo.pt'])->save();

        $this->complete($checkout);

        $subscription = NewsletterSubscription::query()->sole();
        $this->assertSame('ana@exemplo.pt', $subscription->email);
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $subscription->status);
        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
        $this->assertTrue($customer->refresh()->marketing_opt_out_at?->equalTo($refusedAt));
    }

    public function test_sem_a_caixa_nada_muda_a_quem_ja_era_subscritor_ou_tinha_recusado(): void
    {
        // Uma cliente com sessao, subscritora so do resumo mensal e que
        // recusou as ofertas.
        $refusedAt = now()->subMonth()->startOfSecond();
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => $refusedAt]);
        $subscribed = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt', 'topics' => [NewsletterTopics::MONTHLY]]);
        $this->actingAs($customer, 'customer');

        $this->buy(false);

        // Um visitante que tinha saido da newsletter e recusado as ofertas.
        $this->app['auth']->guard('customer')->logout();
        $rui = User::factory()->create(['email' => 'rui@exemplo.pt', 'marketing_opt_out_at' => $refusedAt]);
        $left = NewsletterSubscription::factory()->create([
            'email' => 'rui@exemplo.pt',
            'status' => NewsletterSubscription::STATUS_UNSUBSCRIBED,
            'unsubscribed_at' => now()->subWeek(),
        ]);

        $this->buy(null, 'rui@exemplo.pt');

        $subscribed->refresh();
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscribed->status);
        $this->assertSame([NewsletterTopics::MONTHLY], $subscribed->topics);
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $left->refresh()->status);
        $this->assertTrue($customer->refresh()->marketing_opt_out_at?->equalTo($refusedAt));
        $this->assertTrue($rui->refresh()->marketing_opt_out_at?->equalTo($refusedAt));
        $this->assertSame(2, NewsletterSubscription::query()->count());
        Mail::assertNotQueued(NewsletterConfirmationMail::class);
    }

    public function test_marcar_e_desmarcar_no_mesmo_carrinho_nao_inscreve(): void
    {
        $cart = $this->cartWith();
        $this->step1($cart, true);
        $this->step1($cart, false);

        $checkout = $this->pay($cart);
        $this->assertNull($checkout->newsletter_opt_in);
        $this->assertNull($checkout->marketing_opt_out);

        $this->complete($checkout);

        $this->assertSame(0, NewsletterSubscription::query()->count());
        Mail::assertNotQueued(NewsletterConfirmationMail::class);
    }

    public function test_o_tique_de_uma_pagina_antiga_nao_inscreve(): void
    {
        // A pagina de antes do deploy mandava `reminder_mode`: o tique fica
        // na versao 1, que so autorizava o lembrete do carrinho.
        $cart = $this->cartWith();
        $this->step1($cart, true, extra: ['reminder_mode' => 'opt_in']);

        $checkout = $this->pay($cart);
        $this->assertNull($checkout->newsletter_opt_in);
        $this->assertNull($checkout->marketing_opt_out);

        $this->complete($checkout);

        $this->assertSame(0, NewsletterSubscription::query()->count());
    }

    public function test_um_checkout_antigo_pago_depois_nao_inscreve(): void
    {
        $refusedAt = now()->subMonth()->startOfSecond();
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => $refusedAt]);
        $this->actingAs($customer, 'customer');

        $cart = $this->cartWith();
        $this->step1($cart, null);
        $checkout = $this->pay($cart);

        // Criado antes do deploy: a caixa do passo 3 desmarcada.
        $checkout->forceFill(['newsletter_opt_in' => null, 'marketing_opt_out' => false])->save();

        // Multibanco: a referencia antes, o dinheiro depois do deploy.
        $this->complete($checkout, ['payment_status' => 'unpaid']);
        $this->complete($checkout, [], 'checkout.session.async_payment_succeeded');

        $this->assertSame('paid', Order::query()->sole()->payment_status);
        $this->assertSame(0, NewsletterSubscription::query()->count());
        Mail::assertNotQueued(NewsletterConfirmationMail::class);
        $this->assertTrue($customer->refresh()->marketing_opt_out_at?->equalTo($refusedAt));
    }

    public function test_o_pagamento_entregue_duas_vezes_manda_uma_so_confirmacao(): void
    {
        $cart = $this->cartWith();
        $this->step1($cart, true);
        $checkout = $this->pay($cart);

        $this->complete($checkout);

        // Bem depois do prazo de espera do reenvio: so a passagem para paga
        // inscreve.
        $this->travel(30)->minutes();
        $this->complete($checkout);

        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
        $this->assertSame(1, Order::query()->count());
    }

    public function test_o_checkout_novo_grava_marketing_opt_out_false_com_a_caixa_e_null_sem_ela(): void
    {
        $ticked = $this->cartWith();
        $this->step1($ticked, true);
        $checkout = $this->pay($ticked);

        $this->assertTrue($checkout->newsletter_opt_in);
        $this->assertFalse($checkout->marketing_opt_out);

        // Uma pagina antiga ainda manda a caixa do passo 3: ignorada.
        $unticked = $this->cartWith();
        $this->step1($unticked, false, 'rui@exemplo.pt');
        $checkout = $this->pay($unticked, 'rui@exemplo.pt', ['marketing_opt_out' => '1']);

        $this->assertNull($checkout->newsletter_opt_in);
        $this->assertNull($checkout->marketing_opt_out);
    }

    public function test_a_caixa_desmarcada_no_pagar_estreita_o_tique_que_ficou_gravado(): void
    {
        // O desmarcar do passo 1 nao chegou a gravar (um 429, um 5xx, a rede):
        // o "Pagar" leva o estado da caixa e ganha.
        $cart = $this->cartWith();
        $this->step1($cart, true);

        $checkout = $this->pay($cart, overrides: ['newsletter' => false]);
        $this->assertNull($checkout->newsletter_opt_in);
        $this->assertNull($checkout->marketing_opt_out);

        // O desmarcar fica tambem na prova, e o lembrete do carrinho perde o
        // consentimento.
        $this->assertNull(app(CartEmail::class)->consentFor($cart->fresh(), 'ana@exemplo.pt'));
        $this->assertSame(
            [CartReminderConsent::ACTION_GRANTED, CartReminderConsent::ACTION_WITHDRAWN],
            CartReminderConsent::query()->orderBy('id')->pluck('action')->all(),
        );

        $this->complete($checkout);

        $this->assertSame(0, NewsletterSubscription::query()->count());
        Mail::assertNotQueued(NewsletterConfirmationMail::class);
    }

    public function test_a_caixa_no_pagar_nunca_concede_sem_o_tique_gravado(): void
    {
        $unticked = $this->cartWith();
        $this->step1($unticked, false);
        $checkout = $this->pay($unticked, overrides: ['newsletter' => true]);

        $this->assertNull($checkout->newsletter_opt_in);
        $this->assertNull($checkout->marketing_opt_out);
        $this->assertSame(0, CartReminderConsent::query()->where('action', CartReminderConsent::ACTION_GRANTED)->count());

        // Um tique de uma pagina antiga (versao 1) tambem nao chega.
        $old = $this->cartWith();
        $this->step1($old, true, 'rui@exemplo.pt', ['reminder_mode' => 'opt_in']);
        $checkout = $this->pay($old, 'rui@exemplo.pt', ['newsletter' => true]);

        $this->assertNull($checkout->newsletter_opt_in);
        $this->assertNull($checkout->marketing_opt_out);
    }

    public function test_sem_a_caixa_no_pagar_o_tique_gravado_vale(): void
    {
        // Uma pagina de antes desta mudanca nao manda `newsletter`: nada estreita.
        $cart = $this->cartWith();
        $this->step1($cart, true);
        $checkout = $this->pay($cart);

        $this->assertTrue($checkout->newsletter_opt_in);
        $this->assertFalse($checkout->marketing_opt_out);

        $marked = $this->cartWith();
        $this->step1($marked, true, 'rui@exemplo.pt');
        $checkout = $this->pay($marked, 'rui@exemplo.pt', ['newsletter' => true]);

        $this->assertTrue($checkout->newsletter_opt_in);
        $this->assertFalse($checkout->marketing_opt_out);
    }

    public function test_a_recusa_de_ofertas_de_uma_pagina_antiga_com_sessao_passa_para_a_conta(): void
    {
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => null]);
        $this->actingAs($customer, 'customer');

        // A pagina de antes do deploy: o passo 1 com `reminder_mode` e a
        // caixa "nao quero ofertas" do passo 3 marcada.
        $cart = $this->cartWith();
        $this->step1($cart, true, extra: ['reminder_mode' => 'opt_in']);
        $checkout = $this->pay($cart, overrides: ['marketing_opt_out' => '1']);

        $this->assertNull($checkout->newsletter_opt_in);
        $this->assertNull($checkout->marketing_opt_out);
        $refusedAt = $customer->refresh()->marketing_opt_out_at;
        $this->assertNotNull($refusedAt);

        $this->complete($checkout);

        $this->assertTrue($customer->refresh()->marketing_opt_out_at?->equalTo($refusedAt));
        $this->assertSame(0, NewsletterSubscription::query()->count());
    }

    public function test_a_recusa_de_uma_pagina_antiga_ganha_ao_tique_novo_e_nao_muda_uma_recusa_antiga(): void
    {
        // O tique novo noutro separador, e o "Pagar" pela pagina antiga com a
        // recusa: a recusa e o ultimo ato e estreita a caixa.
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => null]);
        $this->actingAs($customer, 'customer');

        $cart = $this->cartWith();
        $this->step1($cart, true);
        $checkout = $this->pay($cart, overrides: ['marketing_opt_out' => '1']);

        $this->assertNull($checkout->newsletter_opt_in);
        $this->complete($checkout);
        $this->assertNotNull($customer->refresh()->marketing_opt_out_at);
        $this->assertSame(0, NewsletterSubscription::query()->count());

        // Uma recusa que ja havia guarda a data dela; `0` nao faz nada.
        $refusedAt = now()->subMonth()->startOfSecond();
        $customer->forceFill(['marketing_opt_out_at' => $refusedAt])->save();
        $this->pay($this->cartWith(), overrides: ['marketing_opt_out' => '1']);
        $this->assertTrue($customer->refresh()->marketing_opt_out_at?->equalTo($refusedAt));

        $customer->forceFill(['marketing_opt_out_at' => null])->save();
        $this->pay($this->cartWith(), overrides: ['marketing_opt_out' => '0']);
        $this->assertNull($customer->refresh()->marketing_opt_out_at);
    }

    public function test_a_recusa_de_uma_pagina_antiga_sem_sessao_nao_toca_em_nenhuma_conta(): void
    {
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => null]);

        $this->pay($this->cartWith(), overrides: ['marketing_opt_out' => '1']);

        $this->assertNull($customer->refresh()->marketing_opt_out_at);
    }

    public function test_quem_recusa_so_as_ofertas_depois_do_pagar_nao_fica_inscrito(): void
    {
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => null]);
        $this->actingAs($customer, 'customer');

        $cart = $this->cartWith();
        $this->step1($cart, true);
        $checkout = $this->pay($cart);

        // Entre o "Pagar" e o pagamento recusou so as ofertas, na conta.
        $this->travel(2)->days();
        $refusedAt = now()->startOfSecond();
        $customer->forceFill(['marketing_opt_out_at' => $refusedAt])->save();

        $this->complete($checkout);

        $this->assertSame(0, NewsletterSubscription::query()->count());
        Mail::assertNotQueued(NewsletterConfirmationMail::class);
        $this->assertTrue($customer->refresh()->marketing_opt_out_at?->equalTo($refusedAt));
    }

    public function test_o_tique_de_outro_email_nao_vale_para_o_email_do_pagar(): void
    {
        $cart = $this->cartWith();
        $this->step1($cart, true, 'ana@exemplo.pt');

        $checkout = $this->pay($cart, 'rui@exemplo.pt');

        $this->assertNull($checkout->newsletter_opt_in);
        $this->assertNull($checkout->marketing_opt_out);
    }

    public function test_quem_recusa_depois_do_pagar_fica_recusado(): void
    {
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt']);
        $this->actingAs($customer, 'customer');

        $cart = $this->cartWith();
        $this->step1($cart, true);
        $checkout = $this->pay($cart);

        // Entre o "Pagar" e o pagamento (um Multibanco pago dias depois),
        // saiu de tudo pelo link de um email.
        $this->travel(2)->days();
        $customer->forceFill(['marketing_opt_out_at' => now()])->save();
        $left = NewsletterSubscription::factory()->create([
            'email' => 'ana@exemplo.pt',
            'status' => NewsletterSubscription::STATUS_UNSUBSCRIBED,
            'unsubscribed_at' => now(),
        ]);

        $this->complete($checkout);

        $this->assertNotNull($customer->refresh()->marketing_opt_out_at);
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $left->refresh()->status);
    }

    public function test_quem_sai_so_da_newsletter_depois_do_pagar_continua_a_recusar_ofertas(): void
    {
        $refusedAt = now()->subMonth()->startOfSecond();
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => $refusedAt]);
        $this->actingAs($customer, 'customer');

        $cart = $this->cartWith();
        $this->step1($cart, true);
        $checkout = $this->pay($cart);

        // Entre o "Pagar" e o pagamento saiu da newsletter (so dela): a
        // recusa mais recente ganha, seja ela qual for.
        $this->travel(2)->days();
        NewsletterSubscription::factory()->create([
            'email' => 'ana@exemplo.pt',
            'status' => NewsletterSubscription::STATUS_UNSUBSCRIBED,
            'unsubscribed_at' => now(),
        ]);

        $this->complete($checkout);

        $this->assertTrue($customer->refresh()->marketing_opt_out_at?->equalTo($refusedAt));
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, NewsletterSubscription::query()->sole()->status);
    }

    public function test_uma_falha_da_inscricao_nao_desfaz_o_pagamento_e_fica_no_relatorio(): void
    {
        Exceptions::fake();
        // O ficheiro e a linha de uma excecao sao os de onde nasce.
        $boom = new RuntimeException('A newsletter rebentou com ana@exemplo.pt.');
        $signup = new class(app(Subscriptions::class), app(CartEmail::class)) extends CheckoutSignup
        {
            public ?RuntimeException $boom = null;

            public function afterPayment(Order $order): void
            {
                throw $this->boom ?? new RuntimeException('Sem excecao.');
            }
        };
        $signup->boom = $boom;
        $this->app->instance(CheckoutSignup::class, $signup);

        $order = $this->buy(true);

        $this->assertSame('paid', $order->refresh()->payment_status);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), (string) $order->getKey())
            && str_contains($exception->getMessage(), $boom->getFile().':'.$boom->getLine())
            && ! str_contains($exception->getMessage(), '@'));
    }

    public function test_a_conta_da_equipa_nunca_muda(): void
    {
        $refusedAt = now()->subMonth()->startOfSecond();
        $staff = User::factory()->admin()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => $refusedAt]);
        $order = Order::factory()->paid()->create(['email' => 'ana@exemplo.pt']);
        Checkout::factory()->create([
            'order_id' => $order->id, 'status' => 'completed', 'user_id' => $staff->id,
            'newsletter_opt_in' => true, 'marketing_opt_out' => false, 'created_at' => now()->subDay(),
        ]);

        app(CheckoutSignup::class)->afterPayment($order);

        $this->assertTrue($staff->refresh()->marketing_opt_out_at?->equalTo($refusedAt));
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, NewsletterSubscription::query()->sole()->status);
    }

    public function test_a_pagina_da_compra_nao_oferece_a_newsletter_a_quem_marcou_a_caixa(): void
    {
        $order = Order::factory()->paid()->create(['email' => 'ana@exemplo.pt']);
        $ticked = Checkout::factory()->create(['order_id' => $order->id, 'status' => 'completed', 'newsletter_opt_in' => true]);

        $this->get('/compra/'.$ticked->token)
            ->assertInertia(fn (Assert $page) => $page->where('purchase.canJoinNewsletter', false));

        $other = Order::factory()->paid()->create(['email' => 'rui@exemplo.pt']);
        $unticked = Checkout::factory()->create(['order_id' => $other->id, 'status' => 'completed', 'newsletter_opt_in' => null]);

        $this->get('/compra/'.$unticked->token)
            ->assertInertia(fn (Assert $page) => $page->where('purchase.canJoinNewsletter', true));
    }
}
