<?php

namespace Tests\Feature\Email;

use App\Automations\Automations;
use App\Automations\BackInStockAutomation;
use App\Automations\NewsletterWelcomeAutomation;
use App\Automations\WinBackAutomation;
use App\Customers\RepeatOffers;
use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Email\Locale\ProductNames;
use App\Email\OutboxDelivery;
use App\Email\Tracking\ClickTracking;
use App\Mail\BackInStockMail;
use App\Mail\NewsletterConfirmationMail;
use App\Mail\OrderConfirmationMail;
use App\Mail\OrderPaymentReceivedMail;
use App\Mail\RepeatOfferMail;
use App\Mail\WelcomePromoCodeMail;
use App\Models\AutomationRun;
use App\Models\EmailLink;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\ProductTranslation;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\Subscriptions;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\Feature\Newsletter\ScriptedTransport;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * A moldura dos emails noutras linguas: o texto fixo das vistas, o dinheiro e
 * as datas, os nomes dos produtos e os links. A lingua e sempre a do email
 * (`->locale()`, senao a de omissao), nunca a do pedido que o pos na fila. Em
 * portugues sai tudo como antes, byte a byte (os instantaneos de
 * tests/Fixtures/mail, que nunca se regravam).
 */
class LocalizedMailChromeTest extends TestCase
{
    use ComparesMailFixtures;
    use FakesStripe;
    use RefreshDatabase;

    private const CONFIRM_URL = 'https://loja.test/newsletter/confirmar/tok123';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeStripe();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->fixMailEnvironment();
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'es', 'en', 'fr']);
    }

    /**
     * A encomenda dos instantaneos portugueses (OrderMailTemplatesTest), sem
     * aspas nem apostrofos.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = [], ?Variant $vase = null): Order
    {
        $order = Order::factory()->create([
            'order_number' => '2026-0042',
            'customer_name' => 'Ana Silva',
            'email' => 'ana@example.com',
            'status' => 'pending_payment',
            'payment_status' => 'pending',
            'payment_method' => 'bank_transfer',
            'subtotal_cents' => 4500,
            'promo_code' => 'VERAO10',
            'discount_cents' => 450,
            'shipping_cents' => 350,
            'total_cents' => 4400,
            'shipping_method_name' => 'CTT Expresso',
            'stripe_payment_intent_id' => null,
            ...$overrides,
        ]);

        OrderItem::factory()->for($order)->create([
            'variant_id' => $vase?->id,
            'product_name' => 'Vaso Geométrico',
            'variant_label' => 'Grande',
            'unit_price_cents' => 1500,
            'qty' => 2,
            'line_total_cents' => 3000,
        ]);
        OrderItem::factory()->for($order)->create([
            'variant_id' => null,
            'product_name' => 'Marcador de livro',
            'variant_label' => null,
            'unit_price_cents' => 1500,
            'qty' => 1,
            'line_total_cents' => 1500,
        ]);

        return $order;
    }

    private function clearOrders(): void
    {
        OrderItem::query()->delete();
        Order::query()->delete();
    }

    /** @param  array<string, mixed>  $overrides */
    private function multibancoOrder(array $overrides = [], ?Variant $vase = null): Order
    {
        return $this->order([
            'payment_method' => 'stripe',
            'stripe_payment_intent_id' => 'pi_mb',
            'shipping_address' => ['name' => 'Ana Silva', 'line1' => 'Rua das Flores 1', 'postalCode' => '4000-123', 'city' => 'Porto', 'country' => 'PT'],
            'multibanco_reference' => [
                'entity' => '12345',
                'reference' => '123456789',
                // 2 de dezembro, 10:49 em Lisboa.
                'expires_at' => Carbon::parse('2026-12-02 10:49:00')->getTimestamp(),
                'voucher_url' => 'https://payments.stripe.com/multibanco/voucher/test_abc',
            ],
            ...$overrides,
        ], $vase);
    }

    /** Um produto com o nome em ingles (e sem frances), e a sua variante. */
    private function translatedVase(): Variant
    {
        $product = Product::factory()->create(['name' => 'Vaso Geométrico', 'slug' => 'vaso-geometrico']);
        ProductTranslation::query()->create(['product_id' => $product->id, 'locale' => 'en', 'name' => 'Geometric Vase']);

        return Variant::factory()->for($product)->create(['stock' => 3]);
    }

    private function customer(string $email = 'ana@exemplo.pt'): User
    {
        return User::factory()->create(['email' => $email, 'name' => 'Ana Silva']);
    }

    private function automationRun(string $automation, string $subjectType, int $subjectId, string $email, string $family, int $step = 1): AutomationRun
    {
        return AutomationRun::factory()->create([
            'automation' => $automation,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'step' => $step,
            'email' => $email,
            'family' => $family,
        ]);
    }

    private function automationMail(string $key, AutomationRun $run, ?string $locale): Mailable
    {
        return app(Automations::class)->get($key)->mail($run, $locale);
    }

    /** O caminho e a assinatura de um link absoluto, para o pedido do teste. */
    private function path(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }

    public function test_portuguese_fixtures_are_unchanged(): void
    {
        // Os 18 instantaneos correm nos seus testes (OrderMailTemplatesTest,
        // OtherMailTemplatesTest), sem os regravar. Aqui, o que esta fase
        // podia estragar: um email sem lingua, montado com o pedido noutra
        // lingua (`/en/...`), sai em portugues, e com `->locale('pt')` tambem.
        app()->setLocale('en');

        $this->assertMatchesMailFixture(new OrderConfirmationMail($this->order()), 'orders/confirmation');
        $this->clearOrders();
        $this->assertMatchesMailFixture((new OrderConfirmationMail($this->multibancoOrder()))->locale('pt'), 'orders/confirmation-multibanco');
        $this->assertMatchesMailFixture(new NewsletterConfirmationMail(self::CONFIRM_URL), 'other/newsletter-confirmation');
        $this->assertMatchesMailFixture((new NewsletterConfirmationMail(self::CONFIRM_URL))->locale('pt'), 'other/newsletter-confirmation');
    }

    public function test_english_order_confirmation_matches_its_fixture(): void
    {
        $vase = $this->translatedVase();

        $mail = (new OrderConfirmationMail($this->order(vase: $vase)))->locale('en');
        $this->assertSame('Order 2026-0042 confirmed', $mail->envelope()->subject);
        $this->assertMatchesMailFixture($mail, 'en/orders/confirmation');

        $this->clearOrders();
        $mail = (new OrderConfirmationMail($this->multibancoOrder(vase: $vase)))->locale('en');
        $this->assertSame('Order 2026-0042: payment pending', $mail->envelope()->subject);
        $this->assertMatchesMailFixture($mail, 'en/orders/confirmation-multibanco');

        // Nada de portugues na moldura.
        $html = (string) $mail->render();
        foreach (['Artigo', 'Desconto', 'Portes', 'Entidade', 'Pagar até', 'Ver a referência', 'Todos os direitos'] as $portuguese) {
            $this->assertStringNotContainsString($portuguese, $html);
        }
        $this->assertStringContainsString('lang="en"', $html);
    }

    public function test_english_newsletter_confirmation_matches_its_fixture(): void
    {
        $mail = (new NewsletterConfirmationMail('https://loja.test/en/newsletter/confirmar/tok123'))->locale('en');

        $this->assertSame('Confirm your newsletter subscription', $mail->envelope()->subject);
        $this->assertMatchesMailFixture($mail, 'en/other/newsletter-confirmation');
    }

    public function test_the_newsletter_confirmation_link_follows_the_subscription_language(): void
    {
        Mail::fake();
        $subscriptions = app(Subscriptions::class);

        // Pedida em ingles: o link leva o /en, que e onde a pessoa confirma.
        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER, locale: 'en');
        // Sem lingua guardada, num pedido que corre em ingles: sem prefixo.
        app()->setLocale('en');
        $subscriptions->request('rui@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);
        app()->setLocale('pt');

        $urls = [];
        Mail::assertQueued(NewsletterConfirmationMail::class, function (NewsletterConfirmationMail $mail) use (&$urls): bool {
            $urls[$mail->to[0]['address']] = $mail->confirmUrl;

            return true;
        });

        $this->assertStringStartsWith('https://loja.test/en/newsletter/confirmar/', $urls['ana@exemplo.pt'] ?? '');
        $this->assertStringStartsWith('https://loja.test/newsletter/confirmar/', $urls['rui@exemplo.pt'] ?? '');

        // Uma lingua que a loja desligou: sem prefixo (nunca um 404).
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);
        Mail::fake();
        $subscriptions->request('lea@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER, locale: 'fr');
        Mail::assertQueued(NewsletterConfirmationMail::class, fn (NewsletterConfirmationMail $mail): bool => str_starts_with($mail->confirmUrl, 'https://loja.test/newsletter/confirmar/'));
    }

    public function test_variable_fallbacks_are_translated(): void
    {
        // Sem nome, o "cliente" do catalogo e portugues: noutra lingua, o dessa lingua.
        $order = $this->order(['status' => 'paid', 'payment_status' => 'paid', 'paid_at' => now(), 'customer_name' => '']);

        $this->assertStringContainsString('Olá cliente, o pagamento', (string) (new OrderPaymentReceivedMail($order))->render());
        $this->assertStringContainsString('Hi there, the payment', (string) (new OrderPaymentReceivedMail($order))->locale('en')->render());
        $this->assertStringContainsString('Hola, cliente.', (string) (new OrderPaymentReceivedMail($order))->locale('es')->render());
        $this->assertStringContainsString('Bonjour à toi,', (string) (new OrderPaymentReceivedMail($order))->locale('fr')->render());
    }

    public function test_money_and_dates_follow_the_locale(): void
    {
        foreach (['pt', 'es', 'fr'] as $locale) {
            $this->assertSame('1 234,56 €', MailFormat::money(123456, $locale));
        }
        $this->assertSame('€1,234.56', MailFormat::money(123456, 'en'));
        $this->assertSame('€0.50', MailFormat::money(50, 'en'));

        $day = CarbonImmutable::parse('2026-01-05 10:00:00');
        foreach (['pt', 'es', 'en', 'fr'] as $locale) {
            $this->assertSame('05/01/2026', MailFormat::date($day, $locale));
        }

        $deadline = Carbon::createFromTimestamp(Carbon::parse('2026-12-02 10:49:00')->getTimestamp(), 'Europe/Lisbon');
        $this->assertSame('2 de dezembro de 2026, 10:49', MailFormat::deadline($deadline, 'pt'));
        $this->assertSame('2 de diciembre de 2026, 10:49', MailFormat::deadline($deadline, 'es'));
        $this->assertSame('2 December 2026, 10:49', MailFormat::deadline($deadline, 'en'));
        $this->assertSame('2 décembre 2026, 10:49', MailFormat::deadline($deadline, 'fr'));

        // Nos emails: as variaveis do template e o texto fixo.
        $paid = $this->order(['status' => 'paid', 'payment_status' => 'paid', 'paid_at' => now()]);
        $this->assertStringContainsString('(€44.00)', (string) (new OrderPaymentReceivedMail($paid))->locale('en')->render());
        $this->assertStringContainsString('(44,00 €)', (string) (new OrderPaymentReceivedMail($paid))->locale('fr')->render());

        $welcome = PromoCode::factory()->create([
            'code' => 'BEMVINDO-XY12',
            'value' => 500,
            'min_subtotal_cents' => 2000,
            'expires_at' => Carbon::parse('2027-01-24 10:00:00'),
            'channel' => PromoCode::CHANNEL_WELCOME,
            'email' => 'ana@example.com',
        ]);
        $english = (string) (new WelcomePromoCodeMail($welcome))->locale('en')->render();
        $this->assertStringContainsString('€5.00', $english);
        $this->assertStringContainsString('€20.00', $english);
        $this->assertStringContainsString('24/01/2027', $english);
        $this->assertStringNotContainsString('5,00 €', $english);
    }

    public function test_product_names_are_translated_when_there_is_a_translation(): void
    {
        $vase = $this->translatedVase();
        $url = BackInStockAutomation::productUrl($vase);

        // Nas automacoes: o nome traduzido, ou o portugues sem traducao.
        $this->assertStringContainsString('Geometric Vase', (new BackInStockMail($vase, $url))->locale('en')->envelope()->subject);
        $this->assertStringContainsString('Vaso Geométrico', (new BackInStockMail($vase, $url))->locale('fr')->envelope()->subject);
        $this->assertStringContainsString('Vaso Geométrico', (new BackInStockMail($vase, $url))->envelope()->subject);

        $cards = NewsletterWelcomeAutomation::products('en')['products'];
        $this->assertSame([['name' => 'Geometric Vase', 'url' => 'https://loja.test/en/produtos/vaso-geometrico']], $cards);
        $this->assertSame('Vaso Geométrico', NewsletterWelcomeAutomation::products()['products'][0]['name']);

        // Nas encomendas: o nome do registo, traduzido so se o produto ainda
        // existir e tiver traducao.
        $order = $this->order(vase: $vase);
        [$withProduct, $withoutProduct] = $order->items()->orderBy('id')->get()->all();
        $this->assertSame('Geometric Vase', ProductNames::forOrderItem($withProduct, 'en'));
        $this->assertSame('Vaso Geométrico', ProductNames::forOrderItem($withProduct, 'pt'));
        $this->assertSame('Vaso Geométrico', ProductNames::forOrderItem($withProduct, 'fr'));
        $this->assertSame('Marcador de livro', ProductNames::forOrderItem($withoutProduct, 'en'));

        // O produto mudou de nome em portugues: o registo da encomenda fica.
        $vase->product->forceFill(['name' => 'Vaso Novo'])->save();
        $this->assertSame('Vaso Geométrico', ProductNames::forOrderItem($withProduct->fresh() ?? $withProduct, 'fr'));

        $vase->product->delete();
        $this->assertSame('Vaso Geométrico', ProductNames::forOrderItem($withProduct->fresh() ?? $withProduct, 'en'));
    }

    public function test_signed_unsubscribe_and_preferences_links_with_en_prefix_validate(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $this->post('/en/newsletter')->assertStatus(419);

        $subscription = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'en']);
        $subscriptions = app(Subscriptions::class);

        $unsubscribe = $subscriptions->unsubscribeUrl($subscription, 'en');
        $preferences = $subscriptions->preferencesUrl($subscription, 'en');
        $this->assertStringStartsWith("https://loja.test/en/newsletter/sair/{$subscription->id}?signature=", $unsubscribe);
        $this->assertStringStartsWith("https://loja.test/en/email/preferencias/{$subscription->id}?signature=", $preferences);

        // Em portugues (ou sem lingua) fica o de sempre.
        $this->assertSame($subscriptions->unsubscribeUrl($subscription), $subscriptions->unsubscribeUrl($subscription, 'pt'));
        $this->assertStringStartsWith("https://loja.test/newsletter/sair/{$subscription->id}?signature=", $subscriptions->unsubscribeUrl($subscription));

        $this->get($this->path($preferences))->assertOk();
        $this->post((string) parse_url($preferences, PHP_URL_PATH))->assertForbidden();
        $this->post($this->path($preferences), ['topics' => $subscription->topicList()])->assertOk();
        $this->get($this->path($unsubscribe))->assertOk();
        $this->post((string) parse_url($unsubscribe, PHP_URL_PATH))->assertForbidden();
        // A assinatura e a do caminho com o prefixo: sem ele nao vale.
        $this->get(str_replace('/en/', '/', $this->path($unsubscribe)))->assertForbidden();
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->fresh()?->status);

        $this->post($this->path($unsubscribe))->assertOk();
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $subscription->fresh()?->status);

        // A recusa das ofertas, igual.
        $user = $this->customer();
        $offers = app(RepeatOffers::class);
        $optOut = $offers->unsubscribeUrl($user, 'en');
        $this->assertStringStartsWith("https://loja.test/en/ofertas/sair/{$user->id}?signature=", $optOut);
        $this->assertStringStartsWith("https://loja.test/ofertas/sair/{$user->id}?signature=", $offers->unsubscribeUrl($user));

        $this->get($this->path($optOut))->assertOk();
        $this->post((string) parse_url($optOut, PHP_URL_PATH))->assertForbidden();
        $this->assertNull($user->fresh()?->marketing_opt_out_at);
        $this->post($this->path($optOut))->assertOk();
        $this->assertNotNull($user->fresh()?->marketing_opt_out_at);
    }

    public function test_links_in_an_english_email_point_to_en_pages(): void
    {
        $user = $this->customer();

        // A saudade: a loja e a saida das ofertas em /en; o texto em ingles.
        $winBackRun = $this->automationRun(WinBackAutomation::KEY, 'user', $user->id, $user->email, EmailFamily::CUSTOMER);
        $winBack = $this->automationMail(WinBackAutomation::KEY, $winBackRun, 'en');
        $this->assertSame('en', $winBack->locale);
        $html = (string) $winBack->render();
        $this->assertStringContainsString('href="https://loja.test/en"', $html);
        $this->assertStringContainsString("https://loja.test/en/ofertas/sair/{$user->id}?signature=", $html);
        $this->assertStringNotContainsString('https://loja.test/ofertas/sair', $html);
        $this->assertStringContainsString('View the shop', $html);

        // Sem lingua: os links de sempre.
        $portuguese = (string) $this->automationMail(WinBackAutomation::KEY, $winBackRun, null)->render();
        $this->assertStringContainsString('href="https://loja.test/"', $portuguese);
        $this->assertStringContainsString("https://loja.test/ofertas/sair/{$user->id}?signature=", $portuguese);

        // As boas-vindas da newsletter: a loja, os temas e a saida em /en.
        $subscription = NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);
        $welcome = (string) $this->automationMail(NewsletterWelcomeAutomation::KEY, $this->automationRun(NewsletterWelcomeAutomation::KEY, NewsletterWelcomeAutomation::SUBJECT, $subscription->id, 'rui@exemplo.pt', EmailFamily::MARKETING), 'en')->render();
        $this->assertStringContainsString('href="https://loja.test/en"', $welcome);
        $this->assertStringContainsString("https://loja.test/en/email/preferencias/{$subscription->id}?signature=", $welcome);
        $this->assertStringContainsString("https://loja.test/en/newsletter/sair/{$subscription->id}?signature=", $welcome);

        // O produto que voltou e o botao da oferta.
        $vase = $this->translatedVase();
        $this->assertSame('https://loja.test/en/produtos/vaso-geometrico', BackInStockAutomation::productUrl($vase, 'en'));
        $this->assertSame('https://loja.test/produtos/vaso-geometrico', BackInStockAutomation::productUrl($vase));

        $code = PromoCode::factory()->percent(10)->create(['code' => 'VOLTA-ABCD1234', 'expires_at' => Carbon::parse('2026-12-16 10:00:00')]);
        $offer = (string) (new RepeatOfferMail($code, '2026-0042', app(RepeatOffers::class)->unsubscribeUrl($user, 'en')))->locale('en')->render();
        $this->assertStringContainsString('href="https://loja.test/en"', $offer);
        $this->assertStringContainsString('16/12/2026', $offer);
    }

    public function test_a_queued_mail_does_not_take_the_language_of_the_request_that_queued_it(): void
    {
        Mail::fake();
        $user = $this->customer();
        $code = PromoCode::factory()->percent(10)->create(['code' => 'VOLTA-ABCD1234', 'expires_at' => Carbon::parse('2026-12-16 10:00:00')]);

        // O pedido que pos os emails na fila era em ingles (`/en/...`).
        app()->setLocale('en');
        $unsubscribe = app(RepeatOffers::class)->unsubscribeUrl($user);
        Mail::to('ana@exemplo.pt')->locale('pt')->queue(new RepeatOfferMail($code, '2026-0042', $unsubscribe));
        Mail::to('rui@exemplo.pt')->queue(new RepeatOfferMail($code, '2026-0042', $unsubscribe));

        $this->assertStringStartsWith("https://loja.test/ofertas/sair/{$user->id}?signature=", $unsubscribe);

        $rendered = 0;
        Mail::assertQueued(RepeatOfferMail::class, function (RepeatOfferMail $mail) use (&$rendered): bool {
            $html = (string) $mail->render();

            $this->assertStringContainsString('href="https://loja.test"', $html);
            $this->assertStringNotContainsString('https://loja.test/en', $html);
            $this->assertStringContainsString('Ver a loja', $html);
            $this->assertStringContainsString('lang="pt"', $html);
            $this->assertSame('Obrigado pela tua compra: 10 % na próxima', $mail->envelope()->subject);
            $rendered++;

            return true;
        });
        $this->assertSame(2, $rendered);
    }

    public function test_tracked_links_keep_the_prefixed_opt_out_links_untouched(): void
    {
        // Uma quarta as 10:00 (Lisboa = UTC em dezembro): dentro das horas.
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
        $transport = new ScriptedTransport;
        Mail::extend('scripted', fn (): ScriptedTransport => $transport);
        config(['mail.mailers.scripted' => ['transport' => 'scripted'], 'mail.default' => 'scripted']);
        app(ClickTracking::class)->enable();

        $subscription = NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt', 'locale' => 'en']);
        $run = $this->automationRun(NewsletterWelcomeAutomation::KEY, NewsletterWelcomeAutomation::SUBJECT, $subscription->id, 'rui@exemplo.pt', EmailFamily::MARKETING);
        $row = OutboundEmail::factory()->create([
            'email' => 'rui@exemplo.pt',
            'family' => EmailFamily::MARKETING,
            'kind' => NewsletterWelcomeAutomation::KEY,
            'source_type' => OutboundEmail::SOURCE_AUTOMATION,
            'source_id' => $run->id,
            'newsletter_subscription_id' => $subscription->id,
            'locale' => 'en',
        ]);

        $this->assertTrue(app(OutboxDelivery::class)->deliver(
            $row->id,
            fn (): ?string => null,
            fn (): Mailable => $this->automationMail(NewsletterWelcomeAutomation::KEY, $run, 'en'),
            'Teste',
        ));

        $html = (string) $transport->sent[0]->getHtmlBody();
        $text = (string) $transport->sent[0]->getTextBody();
        $unsubscribe = app(Subscriptions::class)->unsubscribeUrl($subscription, 'en');
        $preferences = app(Subscriptions::class)->preferencesUrl($subscription, 'en');

        // A saida e os temas, com o /en, ficam inteiros; so a loja ganha token.
        foreach ([$unsubscribe, $preferences] as $url) {
            $this->assertStringContainsString('href="'.e($url).'"', $html);
            $this->assertStringContainsString($url, $text);
        }
        $tracked = EmailLink::query()->pluck('url')->all();
        $this->assertContains('https://loja.test/en', $tracked);
        foreach ($tracked as $url) {
            $this->assertStringNotContainsString('/sair/', $url);
            $this->assertStringNotContainsString('/preferencias/', $url);
        }
        $this->assertStringNotContainsString('href="https://loja.test/en"', $html);
        // O cabecalho leva sempre a saida sem prefixo (R7).
        $this->assertSame('<'.app(Subscriptions::class)->unsubscribeUrl($subscription).'>', $transport->sent[0]->getHeaders()->get('List-Unsubscribe')?->getBodyAsString());
    }

    public function test_the_list_unsubscribe_header_of_an_english_email_has_no_prefix_and_its_one_click_post_works(): void
    {
        $subscription = NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt', 'locale' => 'en']);
        $subscriptions = app(Subscriptions::class);
        $run = $this->automationRun(NewsletterWelcomeAutomation::KEY, NewsletterWelcomeAutomation::SUBJECT, $subscription->id, 'rui@exemplo.pt', EmailFamily::MARKETING);
        $mail = $this->automationMail(NewsletterWelcomeAutomation::KEY, $run, 'en');

        // O corpo leva o /en; o cabecalho, o de sempre.
        $this->assertStringContainsString(e($subscriptions->unsubscribeUrl($subscription, 'en')), (string) $mail->render());
        $header = $mail->headers()->text['List-Unsubscribe'];
        $this->assertSame('<'.$subscriptions->unsubscribeUrl($subscription).'>', $header);
        $this->assertStringStartsWith("<https://loja.test/newsletter/sair/{$subscription->id}?signature=", $header);
        $this->assertSame('List-Unsubscribe=One-Click', $mail->headers()->text['List-Unsubscribe-Post']);

        // O POST de um clique, para o endereco do cabecalho, sai mesmo.
        $this->post($this->path(trim($header, '<>')), ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $subscription->fresh()?->status);

        // As ofertas: igual.
        $user = $this->customer();
        $offers = app(RepeatOffers::class);
        $promoCode = PromoCode::factory()->percent(10)->create(['code' => 'VOLTA-AB12', 'expires_at' => Carbon::parse('2026-12-16 10:00:00')]);
        $offer = (new RepeatOfferMail($promoCode, '2026-0042', $offers->unsubscribeUrl($user, 'en')))->locale('en');
        $this->assertSame('<'.$offers->unsubscribeUrl($user).'>', $offer->headers()->text['List-Unsubscribe']);
        $this->post($this->path(trim($offer->headers()->text['List-Unsubscribe'], '<>')), ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $this->assertNotNull($user->fresh()?->marketing_opt_out_at);
    }

    public function test_email_links_with_a_prefix_keep_working_after_the_language_is_switched_off(): void
    {
        $subscription = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'en']);
        $subscriptions = app(Subscriptions::class);
        $user = $this->customer();

        // Os links sairam em ingles...
        $unsubscribe = $this->path($subscriptions->unsubscribeUrl($subscription, 'en'));
        $preferences = $this->path($subscriptions->preferencesUrl($subscription, 'en'));
        $offers = $this->path(app(RepeatOffers::class)->unsubscribeUrl($user, 'en'));
        $this->assertStringStartsWith('/en/', $unsubscribe);
        $this->assertStringStartsWith('/en/', $preferences);
        $this->assertStringStartsWith('/en/', $offers);
        // A montra aberta, para que o 404 de depois seja so o da lingua.
        config(['access.store_open' => true]);
        $vase = $this->translatedVase();
        $product = '/en/produtos/'.$vase->product->slug;
        $this->get($product)->assertOk();
        $this->get('/en')->assertOk();

        // ...e depois a loja desligou o ingles.
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'es', 'fr']);

        $this->get($preferences)->assertOk()->assertInertia(fn ($page) => $page->where('locale.current', 'pt'));
        $this->post($preferences, ['topics' => []])->assertOk();
        $this->get($unsubscribe)->assertOk()->assertInertia(fn ($page) => $page->where('locale.current', 'pt'));
        $this->post($unsubscribe)->assertOk();
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $subscription->fresh()?->status);

        $this->get($offers)->assertOk()->assertInertia(fn ($page) => $page->where('locale.current', 'pt'));
        $this->post($offers)->assertOk();
        $this->assertNotNull($user->fresh()?->marketing_opt_out_at);

        $this->get('/en/newsletter/confirmar/'.str_repeat('a', 64))->assertOk()->assertInertia(fn ($page) => $page->where('locale.current', 'pt'));

        // A assinatura continua a ser a do caminho com o prefixo.
        $this->get(str_replace('/en/', '/', $unsubscribe))->assertForbidden();

        // Uma lingua desconhecida da 404, e as outras paginas da montra numa
        // lingua desligada tambem.
        $this->get(str_replace('/en/', '/xx/', $unsubscribe))->assertNotFound();
        $this->get('/en/newsletter/confirmar/'.str_repeat('a', 64).'x')->assertNotFound();
        $this->get('/en')->assertNotFound();
        $this->get($product)->assertNotFound();
    }

    public function test_the_builders_leave_out_a_language_the_store_switched_off(): void
    {
        $subscription = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'fr']);
        $subscriptions = app(Subscriptions::class);
        $offers = app(RepeatOffers::class);
        $user = $this->customer();

        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'es', 'en']);

        $this->assertSame($subscriptions->unsubscribeUrl($subscription), $subscriptions->unsubscribeUrl($subscription, 'fr'));
        $this->assertSame($subscriptions->preferencesUrl($subscription), $subscriptions->preferencesUrl($subscription, 'fr'));
        $this->assertSame($offers->unsubscribeUrl($user), $offers->unsubscribeUrl($user, 'fr'));
        $this->assertStringStartsWith("https://loja.test/newsletter/sair/{$subscription->id}?signature=", $subscriptions->unsubscribeUrl($subscription, 'fr'));

        // Uma ligada continua com o prefixo.
        $this->assertStringStartsWith("https://loja.test/en/newsletter/sair/{$subscription->id}?signature=", $subscriptions->unsubscribeUrl($subscription, 'en'));
    }
}
