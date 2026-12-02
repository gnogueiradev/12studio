<?php

namespace Tests\Feature\Email;

use App\Automations\AbandonedCartAutomation;
use App\Automations\AbandonedPaymentAutomation;
use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Automations\BackInStockAutomation;
use App\Automations\CareTipsAutomation;
use App\Automations\NewsletterWelcomeAutomation;
use App\Automations\WinBackAutomation;
use App\Customers\CustomerLoginLinks;
use App\Email\EmailFamily;
use App\Email\Locale\LocalizedEmails;
use App\Events\OrderStatusChanged;
use App\Jobs\IssueWelcomePromoCode;
use App\Listeners\SendOrderShippedMail;
use App\Mail\AbandonedCartMail;
use App\Mail\ApiKeyCreatedMail;
use App\Mail\CustomerLoginLinkMail;
use App\Mail\NewsletterConfirmationMail;
use App\Mail\NewsletterInviteMail;
use App\Mail\OrderConfirmationMail;
use App\Mail\OrderPaymentReceivedMail;
use App\Mail\OrderShippedMail;
use App\Mail\WelcomePromoCodeMail;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\StockAlert;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\Subscriptions;
use App\Services\ApiKeyService;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Cada email sai na lingua da pessoa: a que ficou guardada onde deu o email
 * (a encomenda, a conta, a inscricao, a linha da caixa de saida), pelo
 * `MailLocale`. Com o interruptor desligado, ou numa lingua que a loja
 * desligou, sai o portugues de sempre (com os links sem prefixo). Os emails
 * para a equipa e as encomendas em maos nao tem lingua e saem em portugues.
 */
class SendsInTheRightLanguageTest extends TestCase
{
    use ComparesMailFixtures;
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        $this->fakeStripe();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->fixMailEnvironment();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'es', 'en', 'fr']);
        app(Automations::class)->enable(AbandonedCartAutomation::KEY, null);
        RateLimiter::clear('cart');
        RateLimiter::clear('checkout');
        RateLimiter::clear('login');
    }

    private function switchOn(): void
    {
        app(LocalizedEmails::class)->enable();
    }

    private function cartWith(): Cart
    {
        $cart = Cart::factory()->create();
        $variant = Variant::factory()->for(Product::factory()->create(['name' => 'Vaso']))
            ->create(['price_cents' => 1500, 'size_label' => 'G']);
        CartItem::factory()->for($cart)->for($variant)->state(['qty' => 2])->create();

        return $cart;
    }

    /** O "Pagar" a serio, no prefixo de `$prefix`. */
    private function pay(string $prefix, string $email = 'ana@example.com'): Checkout
    {
        $cart = $this->cartWith();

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

    /**
     * O aviso do Stripe sobre a sessao deste checkout.
     *
     * @return TestResponse<Response>
     */
    private function webhook(Checkout $checkout, string $type = 'checkout.session.completed', string $paymentStatus = 'paid'): TestResponse
    {
        $session = $this->stripe['sessions'][(string) $checkout->stripe_session_id];
        unset($session['request'], $session['url']);

        $body = (string) json_encode([
            'id' => 'evt_'.Str::random(16),
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => [...$session, 'status' => 'complete', 'payment_status' => $paymentStatus, 'payment_intent' => 'pi_123']],
        ]);
        $timestamp = now()->getTimestamp();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", self::stripeWebhookSecret());

        return $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    /** Um Multibanco por pagar, como o Stripe o devolve. */
    private function multibancoPending(): void
    {
        $this->stripePaymentIntent('pi_123', [
            'status' => 'requires_action',
            'next_action' => ['type' => 'multibanco_display_details', 'multibanco_display_details' => [
                'entity' => '12345',
                'reference' => '123456789',
                'expires_at' => now()->addDays(7)->getTimestamp(),
                'hosted_voucher_url' => 'https://payments.stripe.com/multibanco/voucher/test_abc',
            ]],
            'latest_charge' => ['payment_method_details' => ['type' => 'multibanco']],
        ]);
    }

    /**
     * O unico email queued ou enviado desta classe (a fila e o envio na
     * hora sao a mesma coisa para o que se quer saber: a lingua).
     *
     * @template T of Mailable
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function theMail(string $class): Mailable
    {
        $mails = Mail::queued($class)->merge(Mail::sent($class));
        $this->assertCount(1, $mails, "Esperava um {$class}.");

        return $mails->first();
    }

    /** A encomenda dos instantaneos portugueses (OrderMailTemplatesTest), enviada. */
    private function shippedOrder(?string $locale, string $email = 'ana@example.com', string $channel = 'website'): Order
    {
        $order = Order::factory()->create([
            'order_number' => '2026-0042',
            'customer_name' => 'Ana Silva',
            'email' => $email,
            'status' => 'shipped',
            'payment_status' => 'paid',
            'payment_method' => 'bank_transfer',
            'paid_at' => now(),
            'subtotal_cents' => 4500,
            'promo_code' => 'VERAO10',
            'discount_cents' => 450,
            'shipping_cents' => 350,
            'total_cents' => 4400,
            'shipping_method_name' => 'CTT Expresso',
            'stripe_payment_intent_id' => null,
            'tracking_number' => 'RR123456789PT',
            'tracking_url' => 'https://tracking.example/RR123456789PT',
            'locale' => $locale,
            'sales_channel' => $channel,
        ]);

        OrderItem::factory()->for($order)->create([
            'product_name' => 'Vaso Geométrico',
            'variant_label' => 'Grande',
            'unit_price_cents' => 1500,
            'qty' => 2,
            'line_total_cents' => 3000,
        ]);
        OrderItem::factory()->for($order)->create([
            'product_name' => 'Marcador de livro',
            'variant_label' => null,
            'unit_price_cents' => 1500,
            'qty' => 1,
            'line_total_cents' => 1500,
        ]);

        return $order;
    }

    private function ship(Order $order): void
    {
        app(SendOrderShippedMail::class)->handle(new OrderStatusChanged($order, 'ready_to_ship', 'shipped'));
    }

    public function test_an_english_buyer_gets_the_confirmation_payment_and_shipping_mails_in_english(): void
    {
        $this->switchOn();
        $this->multibancoPending();

        $checkout = $this->pay('/en');
        $this->webhook($checkout, paymentStatus: 'unpaid')->assertNoContent();

        $confirmation = $this->theMail(OrderConfirmationMail::class);
        $this->assertSame('en', $confirmation->locale);
        $this->assertStringContainsString('lang="en"', (string) $confirmation->render());

        // Pagou depois (Multibanco): o "pagamento recebido", tambem em ingles.
        $this->webhook($checkout, 'checkout.session.async_payment_succeeded')->assertNoContent();

        $received = $this->theMail(OrderPaymentReceivedMail::class);
        $this->assertSame('en', $received->locale);
        $this->assertStringContainsString('lang="en"', (string) $received->render());

        $order = Order::query()->sole();
        $order->forceFill(['status' => 'shipped', 'tracking_number' => 'RR1'])->save();
        $this->ship($order);

        $shipped = $this->theMail(OrderShippedMail::class);
        $this->assertSame('en', $shipped->locale);
        $this->assertStringContainsString('lang="en"', (string) $shipped->render());
    }

    public function test_switch_off_sends_portuguese_even_with_a_stored_locale(): void
    {
        // O interruptor nunca foi ligado.
        $this->ship($this->shippedOrder('en'));

        $shipped = $this->theMail(OrderShippedMail::class);
        $this->assertSame('pt', $shipped->locale);
        $this->assertMatchesMailFixture($shipped, 'orders/shipped');

        // Uma compra em ingles: a confirmacao sai em portugues e a encomenda guarda a lingua.
        Mail::fake();
        $this->webhook($this->pay('/en'))->assertNoContent();

        $this->assertSame('pt', $this->theMail(OrderConfirmationMail::class)->locale);
        $this->assertSame('en', Order::query()->latest('id')->firstOrFail()->locale);

        // A confirmacao da newsletter: o link segue a lingua da inscricao, o texto nao.
        Mail::fake();
        app(Subscriptions::class)->request('rui@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER, locale: 'en');

        $confirmation = $this->theMail(NewsletterConfirmationMail::class);
        $this->assertSame('pt', $confirmation->locale);
        $this->assertStringStartsWith('https://loja.test/en/newsletter/confirmar/', $confirmation->confirmUrl);
    }

    public function test_a_locale_the_shop_turned_off_sends_portuguese_with_unprefixed_links(): void
    {
        $this->switchOn();
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);

        $this->ship($this->shippedOrder('fr'));

        $shipped = $this->theMail(OrderShippedMail::class);
        $this->assertSame('pt', $shipped->locale);
        $this->assertStringNotContainsString('/fr', (string) $shipped->render());
        $this->assertMatchesMailFixture($shipped, 'orders/shipped');
    }

    public function test_the_abandoned_cart_mail_goes_in_the_users_language(): void
    {
        $this->switchOn();
        $this->abandonedCartOf('ana@exemplo.pt', 'en');

        $this->scheduleAbandonedCarts();
        $row = OutboundEmail::query()->sole();
        $this->assertSame('en', $row->locale);

        app(AutomationSender::class)->sendBatch(10);

        $mail = $this->theMail(AbandonedCartMail::class);
        $this->assertSame('en', $mail->locale);
        $html = (string) $mail->render();
        $this->assertStringContainsString('lang="en"', $html);
        $this->assertStringContainsString('/en/', $html);
    }

    public function test_an_outbox_row_queued_before_the_switch_goes_out_in_the_language_once_it_is_on(): void
    {
        $this->abandonedCartOf('ana@exemplo.pt', 'en');
        $this->abandonedCartOf('rui@exemplo.pt', 'en');
        $this->scheduleAbandonedCarts();

        // A lingua fica guardada na linha mesmo com o interruptor desligado.
        $rows = OutboundEmail::query()->orderBy('id')->get();
        $this->assertSame(['en', 'en'], $rows->pluck('locale')->all());

        // Uma so sai, ainda desligado: portugues, com os links sem prefixo.
        app(AutomationSender::class)->sendBatch(1);
        $first = $this->theMail(AbandonedCartMail::class);
        $this->assertSame('pt', $first->locale);
        $this->assertStringNotContainsString('/en/', (string) $first->render());

        // Ligado, a outra, que ja estava na fila, sai em ingles.
        Mail::fake();
        $this->switchOn();
        app(AutomationSender::class)->sendBatch(10);

        $this->assertSame('en', $this->theMail(AbandonedCartMail::class)->locale);

        // Uma linha antiga (sem lingua) sai em portugues, mesmo ligado.
        Mail::fake();
        $this->abandonedCartOf('lea@exemplo.pt', null);
        $this->scheduleAbandonedCarts();
        $this->assertNull(OutboundEmail::query()->where('email', 'lea@exemplo.pt')->sole()->locale);
        app(AutomationSender::class)->sendBatch(10);

        $this->assertSame('pt', $this->theMail(AbandonedCartMail::class)->locale);
    }

    public function test_a_stored_locale_the_shop_turned_off_leaves_the_outbox_row_in_portuguese(): void
    {
        $this->switchOn();
        $this->abandonedCartOf('ana@exemplo.pt', 'fr');
        $this->scheduleAbandonedCarts();
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);

        app(AutomationSender::class)->sendBatch(10);

        $mail = $this->theMail(AbandonedCartMail::class);
        $this->assertSame('pt', $mail->locale);
        $this->assertStringNotContainsString('/fr', (string) $mail->render());
    }

    public function test_a_manual_order_confirmation_is_portuguese(): void
    {
        $this->switchOn();
        // A mesma pessoa tem conta, em ingles: a encomenda em maos nao tem lingua.
        User::factory()->create(['email' => 'julia@example.test', 'locale' => 'en']);
        $variant = Variant::factory()->stock(5)->create([
            'product_id' => Product::factory()->create(['name' => 'Vaso Espiral'])->id,
            'price_cents' => 2490,
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.encomendas.store'), [
                'user_id' => null,
                'customer_name' => 'Júlia Marques',
                'email' => 'julia@example.test',
                'phone' => '912345678',
                'nif' => '123456789',
                'sales_channel' => 'vinted',
                'external_order_reference' => 'VNT-9981',
                'payment_method' => 'vinted',
                'payment_status' => 'pending',
                'shipping_price' => '3.50',
                'shipping_method_name' => 'CTT Expresso',
                'line1' => 'Rua das Flores 12',
                'line2' => '',
                'postal_code' => '4000-123',
                'city' => 'Porto',
                'country' => 'PT',
                'admin_note' => '',
                'send_confirmation' => true,
                'draft_id' => null,
                'items' => [[
                    'variant_id' => $variant->id,
                    'product_name' => '',
                    'variant_label' => '',
                    'sku' => '',
                    'unit_price' => '24.90',
                    'qty' => 2,
                    'price_override_reason' => '',
                    'fulfillment_mode' => 'in_stock',
                    'vat_rate' => 23,
                ]],
            ])
            ->assertRedirect();

        $mail = $this->theMail(OrderConfirmationMail::class);
        $this->assertSame('pt', $mail->locale);
        $this->assertStringContainsString('lang="pt', (string) $mail->render());
    }

    public function test_internal_mails_stay_portuguese(): void
    {
        $this->switchOn();
        app(ClientRepository::class)->createPersonalAccessGrantClient('Chaves de API do 12studio', 'users');
        $admin = User::factory()->admin()->create(['locale' => 'en']);

        app(ApiKeyService::class)->create($admin, 'Portátil', 'read', 30);

        $mail = $this->theMail(ApiKeyCreatedMail::class);
        // Sem lingua pedida: sai na de omissao, nunca na da conta.
        $this->assertFalse(filled($mail->locale));
        $this->assertStringNotContainsString('lang="en"', (string) $mail->render());
    }

    public function test_the_login_link_follows_the_request_language_then_the_stored_one(): void
    {
        $this->switchOn();
        User::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'es']);

        // Pedido na montra em ingles.
        $this->from('/en/entrar')->post('/en/entrar/enviar', ['email' => 'ana@exemplo.pt'])->assertRedirect();
        $this->assertSame('en', $this->theMail(CustomerLoginLinkMail::class)->locale);

        // Sem pedido (a linha de comandos): a da conta.
        Mail::fake();
        app(CustomerLoginLinks::class)->send('ana@exemplo.pt');
        $this->assertSame('es', $this->theMail(CustomerLoginLinkMail::class)->locale);

        // Desligado, portugues.
        Mail::fake();
        app(LocalizedEmails::class)->disable();
        $this->from('/en/entrar')->post('/en/entrar/enviar', ['email' => 'ana@exemplo.pt'])->assertRedirect();
        $this->assertSame('pt', $this->theMail(CustomerLoginLinkMail::class)->locale);
    }

    public function test_the_newsletter_confirmation_and_invite_follow_the_request_then_the_stored_language(): void
    {
        $this->switchOn();
        $subscriptions = app(Subscriptions::class);

        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER, locale: 'en');
        $this->assertSame('en', $this->theMail(NewsletterConfirmationMail::class)->locale);

        // O convite da lista de espera, sem pedido: a lingua guardada na inscricao.
        Mail::fake();
        NewsletterSubscription::factory()->create([
            'email' => 'rui@exemplo.pt',
            'status' => NewsletterSubscription::STATUS_PENDING,
            'locale' => 'fr',
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);
        $subscriptions->request('rui@exemplo.pt', NewsletterSubscription::SOURCE_WAITLIST);
        $this->assertSame('fr', $this->theMail(NewsletterInviteMail::class)->locale);
    }

    public function test_a_subscription_without_language_confirms_in_the_account_language_with_a_matching_link(): void
    {
        $this->switchOn();
        User::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'en']);

        app(Subscriptions::class)->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);

        // O mesmo caminho do email: o link leva o prefixo da lingua da conta.
        $confirmation = $this->theMail(NewsletterConfirmationMail::class);
        $this->assertSame('en', $confirmation->locale);
        $this->assertStringStartsWith('https://loja.test/en/newsletter/confirmar/', $confirmation->confirmUrl);

        // Com o interruptor desligado o link continua a seguir a lingua (R8), o texto nao.
        Mail::fake();
        app(LocalizedEmails::class)->disable();
        NewsletterSubscription::query()->delete();
        app(Subscriptions::class)->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);

        $off = $this->theMail(NewsletterConfirmationMail::class);
        $this->assertSame('pt', $off->locale);
        $this->assertStringStartsWith('https://loja.test/en/newsletter/confirmar/', $off->confirmUrl);
    }

    public function test_the_welcome_code_goes_in_the_account_language(): void
    {
        $this->switchOn();
        $user = User::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'fr']);

        (new IssueWelcomePromoCode($user->id, 'ana@exemplo.pt'))->handle();

        $this->assertSame('fr', $this->theMail(WelcomePromoCodeMail::class)->locale);
    }

    public function test_a_guest_purchase_fills_a_missing_account_locale_but_never_overwrites_one(): void
    {
        // Conta antiga, sem lingua: a primeira compra em ingles preenche-a.
        $legacy = User::factory()->create(['email' => 'ana@example.com', 'locale' => null]);
        $this->webhook($this->pay('/en'))->assertNoContent();
        $this->assertSame('en', $legacy->refresh()->locale);

        // Conta com lingua escolhida: uma compra sem sessao, num email nao provado, nao a muda.
        $chosen = User::factory()->create(['email' => 'rui@example.com', 'locale' => 'fr']);
        $this->webhook($this->pay('/en', 'rui@example.com'))->assertNoContent();
        $this->assertSame('fr', $chosen->refresh()->locale);
    }

    public function test_a_manual_order_follows_no_account_language_in_later_mails_and_automations(): void
    {
        $this->switchOn();
        User::factory()->create(['email' => 'ana@example.com', 'locale' => 'en']);

        // Encomenda em maos (canal `manual`), sem lingua, com o email de uma conta em ingles.
        $manual = $this->shippedOrder(null, channel: 'manual');
        $this->ship($manual);
        $this->assertSame('pt', $this->theMail(OrderShippedMail::class)->locale);

        // A linha da caixa de saida nasce sem lingua e sai em portugues.
        $automations = app(Automations::class);
        $automations->enable(CareTipsAutomation::KEY, null);
        $automation = $automations->get(CareTipsAutomation::KEY);
        $automations->schedule($automation, new AutomationCandidate('order', $manual->id, 1, 'ana@example.com', EmailFamily::CUSTOMER, CarbonImmutable::now()));
        $this->assertNull(OutboundEmail::query()->sole()->locale);

        // A da loja continua a seguir a conta.
        Mail::fake();
        $manual->forceFill(['order_number' => '2026-0001'])->save();
        $website = $this->shippedOrder(null, 'ana@example.com', 'website');
        $this->ship($website);
        $this->assertSame('en', $this->theMail(OrderShippedMail::class)->locale);
    }

    public function test_a_backoffice_order_with_the_website_channel_has_no_language(): void
    {
        $this->switchOn();
        User::factory()->create(['email' => 'ana@example.com', 'locale' => 'en']);

        $order = $this->shippedOrder(null, channel: 'website');
        $order->forceFill(['created_by_user_id' => User::factory()->admin()->create()->id])->save();

        $this->ship($order);
        $this->assertSame('pt', $this->theMail(OrderShippedMail::class)->locale);

        $automations = app(Automations::class);
        $automations->enable(CareTipsAutomation::KEY, null);
        $automations->schedule($automations->get(CareTipsAutomation::KEY), new AutomationCandidate('order', $order->id, 1, 'ana@example.com', EmailFamily::CUSTOMER, CarbonImmutable::now()));
        $this->assertNull(OutboundEmail::query()->sole()->locale);
    }

    public function test_every_subject_type_stores_its_language_on_the_outbox_row(): void
    {
        $automations = app(Automations::class);
        $now = CarbonImmutable::now();
        $schedule = function (string $key, AutomationCandidate $candidate) use ($automations): OutboundEmail {
            $automations->enable($key, null);
            $run = $automations->schedule($automations->get($key), $candidate);
            $this->assertNotNull($run);

            return OutboundEmail::query()->where('automation_run_id', $run->id)->sole();
        };

        $checkout = Checkout::factory()->create(['locale' => 'es']);
        $this->assertSame('es', $schedule(AbandonedPaymentAutomation::KEY, new AutomationCandidate('checkout', $checkout->id, 1, 'a@exemplo.pt', EmailFamily::REQUEST, $now))->locale);

        $order = $this->shippedOrder('en', 'b@exemplo.pt', 'website');
        $this->assertSame('en', $schedule(CareTipsAutomation::KEY, new AutomationCandidate('order', $order->id, 1, 'b@exemplo.pt', EmailFamily::CUSTOMER, $now))->locale);

        $user = User::factory()->create(['email' => 'c@exemplo.pt', 'locale' => 'fr']);
        $this->assertSame('fr', $schedule(WinBackAutomation::KEY, new AutomationCandidate('user', $user->id, 1, 'c@exemplo.pt', EmailFamily::CUSTOMER, $now))->locale);

        $subscription = NewsletterSubscription::factory()->create(['email' => 'd@exemplo.pt', 'locale' => 'es']);
        $this->assertSame('es', $schedule(NewsletterWelcomeAutomation::KEY, new AutomationCandidate(NewsletterWelcomeAutomation::SUBJECT, $subscription->id, 1, 'd@exemplo.pt', EmailFamily::MARKETING, $now))->locale);

        $alert = StockAlert::query()->create(['variant_id' => Variant::factory()->create()->id, 'email' => 'e@exemplo.pt', 'locale' => 'fr']);
        $this->assertSame('fr', $schedule(BackInStockAutomation::KEY, new AutomationCandidate(BackInStockAutomation::SUBJECT, $alert->id, 1, 'e@exemplo.pt', EmailFamily::REQUEST, $now))->locale);
    }

    private function abandonedCartOf(string $email, ?string $locale): Cart
    {
        $user = User::factory()->create(['email' => $email, 'locale' => $locale]);
        $order = Order::factory()->paid()->channel('website')->create([
            'user_id' => $user->id,
            'email' => $email,
            'status' => 'shipped',
            'created_at' => now()->subMonth(),
        ]);
        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'customer' => null,
            'status' => 'completed',
            'marketing_opt_out' => false,
            'created_at' => now()->subMonth(),
        ]);

        $at = now()->subHours(30);
        $cart = Cart::factory()->create(['user_id' => $user->id, 'created_at' => $at, 'updated_at' => $at]);
        CartItem::factory()->for($cart)->create(['created_at' => $at, 'updated_at' => $at]);

        return $cart;
    }

    private function scheduleAbandonedCarts(): void
    {
        $automations = app(Automations::class);
        $automation = $automations->get(AbandonedCartAutomation::KEY);

        foreach ($automation->due(CarbonImmutable::now()) as $candidate) {
            $automations->schedule($automation, $candidate);
        }
    }
}
