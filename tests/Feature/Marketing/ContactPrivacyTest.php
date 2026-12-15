<?php

namespace Tests\Feature\Marketing;

use App\Email\EmailFamily;
use App\Email\Suppressions;
use App\Mail\NewsletterConfirmationMail;
use App\Marketing\Attribution;
use App\Marketing\ContactKey;
use App\Marketing\ContactPrivacy;
use App\Models\Address;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CartReminderConsent;
use App\Models\Checkout;
use App\Models\ContactNote;
use App\Models\EmailLink;
use App\Models\EmailSuppression;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\NotifySubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\ProductView;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\ReminderOptOut;
use App\Models\RepeatOffer;
use App\Models\User;
use App\Newsletter\Subscriptions;
use App\Shop\CartEmail;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Os direitos do RGPD no CRM: exportar tudo o que se guarda sobre uma pessoa
 * e apagar os dados de marketing, mantendo as encomendas (registo fiscal).
 */
class ContactPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function privacy(): ContactPrivacy
    {
        return app(ContactPrivacy::class);
    }

    private function owner(): User
    {
        return User::factory()->owner()->create();
    }

    /** A pessoa com conta, inscricao, encomenda paga, email enviado e nota. */
    private function ana(): User
    {
        $user = User::factory()->create([
            'name' => 'Ana Silva',
            'email' => 'Ana@Exemplo.pt',
            'phone' => '912345678',
            'created_at' => '2026-10-01 09:00:00',
        ]);

        NewsletterSubscription::factory()->legacy()->create([
            'email' => 'ana@exemplo.pt',
            'source' => NewsletterSubscription::SOURCE_PURCHASE,
            'consent_version' => 1,
            'confirmed_at' => '2026-10-02 10:30:00',
            'created_at' => '2026-10-02 10:00:00',
        ]);

        Order::factory()->paid()->create([
            'order_number' => '2026-0042',
            'email' => 'ana@exemplo.pt',
            'user_id' => $user->id,
            'customer_name' => 'Ana Silva',
            'status' => 'shipped',
            'total_cents' => 2500,
            'delivery_method' => 'hand',
            'contact_preference' => 'whatsapp',
            'shipping_address' => ['line1' => 'Rua das Flores 1', 'city' => 'Lisboa', 'postal_code' => '1000-001'],
            'created_at' => '2026-11-10 12:00:00',
        ]);

        OutboundEmail::factory()->create([
            'email' => 'ana@exemplo.pt',
            'family' => EmailFamily::MARKETING,
            'kind' => OutboundEmail::KIND_NEWSLETTER,
            'status' => OutboundEmail::STATUS_SENT,
            'created_at' => '2026-11-15 10:00:00',
            'sent_at' => '2026-11-15 10:01:00',
        ]);

        ContactNote::query()->create([
            'email' => 'ana@exemplo.pt',
            'user_id' => User::factory()->admin()->create(['name' => 'Rita Admin'])->id,
            'body' => 'Prefere recolha na loja.',
        ]);

        return $user;
    }

    public function test_export_has_everything_the_crm_keeps(): void
    {
        $this->ana();

        NotifySubscription::query()->create(['email' => 'ana@exemplo.pt']);
        PromoCode::factory()->create([
            'code' => 'ANA-VOLTA',
            'channel' => PromoCode::CHANNEL_REPEAT,
            'email' => 'ana@exemplo.pt',
        ]);
        app(Suppressions::class)->suppress('ana@exemplo.pt', EmailSuppression::REASON_COMPLAINT);

        // De outra pessoa: nao pode aparecer.
        Order::factory()->paid()->create(['email' => 'bia@exemplo.pt']);
        ContactNote::query()->create(['email' => 'bia@exemplo.pt', 'body' => 'Outra.']);

        $export = $this->privacy()->export(' ANA@exemplo.pt ');

        $this->assertSame([
            'email', 'account', 'addresses', 'newsletter', 'waitlist', 'customer_base', 'orders',
            'offers', 'promo_codes', 'emails', 'automation_runs', 'stock_alerts', 'carts', 'reminder_consents', 'reminder_opt_out', 'product_views', 'notes',
            'conversations', 'reviews', 'suppression',
        ], array_keys($export));

        $this->assertSame('ana@exemplo.pt', $export['email']);

        $this->assertSame('Ana Silva', $export['account']['name']);
        $this->assertSame('Ana@Exemplo.pt', $export['account']['email']);
        $this->assertSame('912345678', $export['account']['phone']);
        $this->assertNull($export['account']['marketing_opt_out_at']);

        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $export['newsletter']['status']);
        $this->assertSame(NewsletterSubscription::SOURCE_PURCHASE, $export['newsletter']['source']);
        $this->assertSame(1, $export['newsletter']['consent_version']);
        // Uma inscricao v1 (sem temas): so o resumo mensal.
        $this->assertSame(['monthly'], $export['newsletter']['topics']);
        $this->assertStringStartsWith('2026-10-02T10:30:00', (string) $export['newsletter']['confirmed_at']);

        $this->assertCount(1, $export['waitlist']);
        $this->assertFalse($export['customer_base']);

        $this->assertCount(1, $export['orders']);
        $this->assertSame('2026-0042', $export['orders'][0]['order_number']);
        $this->assertSame('shipped', $export['orders'][0]['status']);
        $this->assertSame('paid', $export['orders'][0]['payment_status']);
        $this->assertSame(2500, $export['orders'][0]['total_cents']);
        $this->assertSame('hand', $export['orders'][0]['delivery_method']);
        $this->assertSame('whatsapp', $export['orders'][0]['contact_preference']);

        $this->assertSame([], $export['offers']);

        $this->assertCount(1, $export['promo_codes']);
        $this->assertSame('ANA-VOLTA', $export['promo_codes'][0]['code']);
        $this->assertTrue($export['promo_codes'][0]['is_active']);
        $this->assertFalse($export['promo_codes'][0]['used']);

        $this->assertCount(1, $export['emails']);
        $this->assertSame(EmailFamily::MARKETING, $export['emails'][0]['family']);
        $this->assertSame(OutboundEmail::KIND_NEWSLETTER, $export['emails'][0]['kind']);
        $this->assertSame(OutboundEmail::STATUS_SENT, $export['emails'][0]['status']);

        $this->assertCount(1, $export['notes']);
        $this->assertSame('Prefere recolha na loja.', $export['notes'][0]['body']);
        $this->assertSame('Rita Admin', $export['notes'][0]['author']);

        $this->assertSame(EmailSuppression::REASON_COMPLAINT, $export['suppression']);
    }

    public function test_the_export_downloads_as_a_json_file_without_the_email_in_the_name(): void
    {
        $this->ana();
        $admin = User::factory()->admin()->create();
        $url = route('admin.marketing.contacts.export', ContactKey::encode('ana@exemplo.pt'));

        $response = $this->actingAs($admin)->get($url)->assertOk();

        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringContainsString('contacto-'.now()->format('Y-m-d').'.json', $disposition);
        $this->assertStringNotContainsString('ana', $disposition);
        $this->assertSame('ana@exemplo.pt', $response->json('email'));
        $this->assertSame('2026-0042', $response->json('orders.0.order_number'));

        // Producao nao ve contactos; uma chave de quem nao e contacto e 404.
        $this->actingAs(User::factory()->production()->create())->get($url)->assertForbidden();
        $this->actingAs($admin)
            ->get(route('admin.marketing.contacts.export', ContactKey::encode('ninguem@exemplo.pt')))
            ->assertNotFound();
    }

    public function test_the_export_is_logged_with_the_hash_and_who_exported(): void
    {
        $this->ana();
        $admin = User::factory()->admin()->create();

        Log::spy();

        $this->actingAs($admin)
            ->get(route('admin.marketing.contacts.export', ContactKey::encode('ana@exemplo.pt')))
            ->assertOk();

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context) use ($admin): bool {
            return $context === ['email_hash' => Suppressions::hash('ana@exemplo.pt'), 'user_id' => $admin->id]
                && ! str_contains($message, 'ana');
        })->once();
    }

    public function test_notes_and_emails_stored_without_normalizing_are_exported_and_erased(): void
    {
        // Pelo DB::table, para saltar o mutator da nota: uma linha antiga ou
        // escrita a mao com espacos e maiusculas.
        DB::table('contact_notes')->insert([
            'email' => ' Ana@X.pt ',
            'body' => 'Nota antiga.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('outbound_emails')->insert([
            'email' => ' Ana@X.pt ',
            'family' => EmailFamily::MARKETING,
            'kind' => OutboundEmail::KIND_NEWSLETTER,
            'status' => OutboundEmail::STATUS_SENT,
            'attempts' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $export = $this->privacy()->export('ana@x.pt');

        $this->assertCount(1, $export['notes']);
        $this->assertSame('Nota antiga.', $export['notes'][0]['body']);
        $this->assertCount(1, $export['emails']);

        $this->privacy()->erase('ana@x.pt');

        $this->assertDatabaseCount('contact_notes', 0);
        $this->assertDatabaseCount('outbound_emails', 0);
    }

    public function test_export_includes_clicks_and_attribution_without_urls(): void
    {
        $this->ana();
        $newsletter = Newsletter::factory()->create(['subject' => 'Novidades de dezembro']);
        $outbound = OutboundEmail::query()->where('email', 'ana@exemplo.pt')->firstOrFail();
        $quiet = OutboundEmail::factory()->create(['email' => 'ana@exemplo.pt', 'created_at' => '2026-11-16 10:00:00']);
        $first = EmailLink::factory()->create([
            'outbound_email_id' => $outbound->id,
            'url' => 'https://exemplo.test/produtos/segredo-url',
            'clicks' => 2,
            'first_clicked_at' => '2026-11-16 09:00:00',
            'last_clicked_at' => '2026-11-17 09:00:00',
        ]);
        EmailLink::factory()->create([
            'outbound_email_id' => $outbound->id,
            'clicks' => 1,
            'first_clicked_at' => '2026-11-18 09:00:00',
            'last_clicked_at' => '2026-11-18 09:00:00',
        ]);
        Order::query()->where('order_number', '2026-0042')->firstOrFail()->forceFill([
            'attribution_link_id' => $first->id,
            'attribution_source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'attribution_source_id' => $newsletter->id,
        ])->save();

        $export = $this->privacy()->export('ana@exemplo.pt');

        $this->assertSame('Novidades de dezembro', $export['orders'][0]['attribution']);

        $this->assertSame(3, $export['emails'][0]['clicks']['count']);
        $this->assertStringStartsWith('2026-11-16T09:00:00', (string) $export['emails'][0]['clicks']['first_clicked_at']);
        $this->assertStringStartsWith('2026-11-18T09:00:00', (string) $export['emails'][0]['clicks']['last_clicked_at']);
        $this->assertSame(['count' => 0, 'first_clicked_at' => null, 'last_clicked_at' => null], $export['emails'][1]['clicks']);
        $this->assertSame($quiet->created_at?->format('Y-m-d'), substr((string) $export['emails'][1]['created_at'], 0, 10));

        $json = (string) json_encode($export);
        $this->assertStringNotContainsString('/e/', $json);
        $this->assertStringNotContainsString('segredo-url', $json);
        $this->assertStringNotContainsString($first->token, $json);
        $this->assertStringNotContainsString($first->url_hash, $json);
    }

    public function test_erase_deletes_the_email_links(): void
    {
        $this->ana();
        $mine = OutboundEmail::query()->where('email', 'ana@exemplo.pt')->firstOrFail();
        $other = OutboundEmail::factory()->create(['email' => 'bia@exemplo.pt']);
        EmailLink::factory()->count(2)->create(['outbound_email_id' => $mine->id]);
        $kept = EmailLink::factory()->create(['outbound_email_id' => $other->id]);

        $this->actingAs($this->owner());
        $this->privacy()->erase('ana@exemplo.pt');

        $this->assertDatabaseMissing('email_links', ['outbound_email_id' => $mine->id]);
        $this->assertDatabaseHas('email_links', ['id' => $kept->id]);
    }

    public function test_erase_clears_the_click_attribution_and_keeps_the_orders(): void
    {
        $newsletter = Newsletter::factory()->create(['subject' => 'Novidades de dezembro']);
        $clicked = fn (EmailLink $link): array => ['link_id' => $link->id, 'clicked_at' => '2026-11-19T10:00:00+00:00'];

        // A encomenda e o email guardados sem normalizar (linhas antigas ou
        // escritas a mao): o apagamento chega la na mesma.
        $mine = OutboundEmail::factory()->create(['source_type' => OutboundEmail::SOURCE_NEWSLETTER, 'source_id' => $newsletter->id]);
        DB::table('outbound_emails')->where('id', $mine->id)->update(['email' => ' ANA@Exemplo.pt ']);
        $link = EmailLink::factory()->create(['outbound_email_id' => $mine->id]);
        $order = Order::factory()->paid()->create(['order_number' => '2026-0050']);
        DB::table('orders')->where('id', $order->id)->update([
            'email' => ' ANA@Exemplo.pt ',
            'attribution_link_id' => $link->id,
            'attribution_source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'attribution_source_id' => $newsletter->id,
            'updated_at' => '2026-11-20 10:00:00',
        ]);
        $before = (array) DB::table('orders')->where('id', $order->id)->first();

        // Os checkouts que levavam o clique: o da encomenda, um por pagar com
        // o email, e um do carrinho da conta (com outro email no formulario).
        $ofOrder = Checkout::factory()->create(['order_id' => $order->id, 'status' => 'completed', 'customer' => null, 'attribution' => $clicked($link)]);
        $open = Checkout::factory()->create([
            'customer' => ['name' => 'Ana Silva', 'email' => ' Ana@Exemplo.PT ', 'phone' => '912345678', 'nif' => null],
            'attribution' => $clicked($link),
        ]);
        $account = User::factory()->create(['email' => 'Ana@Exemplo.pt']);
        $cart = Cart::factory()->create();
        DB::table('carts')->where('id', $cart->id)->update(['user_id' => $account->id]);
        $ofCart = Checkout::factory()->create(['cart_id' => $cart->id, 'attribution' => $clicked($link)]);

        // De outra pessoa: fica tudo.
        $theirs = OutboundEmail::factory()->create(['email' => 'bia@exemplo.pt', 'source_type' => OutboundEmail::SOURCE_NEWSLETTER, 'source_id' => $newsletter->id]);
        $theirLink = EmailLink::factory()->create(['outbound_email_id' => $theirs->id]);
        $other = Order::factory()->paid()->create(['email' => 'bia@exemplo.pt']);
        $other->forceFill([
            'attribution_link_id' => $theirLink->id,
            'attribution_source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'attribution_source_id' => $newsletter->id,
        ])->save();
        $otherCheckout = Checkout::factory()->create(['order_id' => $other->id, 'status' => 'completed', 'customer' => null, 'attribution' => $clicked($theirLink)]);

        $this->actingAs($this->owner());
        $this->privacy()->erase('ana@exemplo.pt');

        $this->assertDatabaseMissing('email_links', ['id' => $link->id]);
        $this->assertDatabaseMissing('outbound_emails', ['id' => $mine->id]);

        // A encomenda fica, igual, so sem a origem (nem o `updated_at` mexe).
        $after = (array) DB::table('orders')->where('id', $order->id)->first();
        $this->assertNull($after['attribution_link_id']);
        $this->assertNull($after['attribution_source_type']);
        $this->assertNull($after['attribution_source_id']);
        $unchanged = array_diff_key($before, array_flip(['attribution_link_id', 'attribution_source_type', 'attribution_source_id']));
        $this->assertSame($unchanged, array_intersect_key($after, $unchanged));
        $this->assertNull(Attribution::label($order->fresh() ?? $order));

        foreach ([$ofOrder, $open, $ofCart] as $checkout) {
            $this->assertNull(DB::table('checkouts')->where('id', $checkout->id)->value('attribution'));
        }

        $this->assertDatabaseHas('email_links', ['id' => $theirLink->id]);
        $other = $other->fresh() ?? $other;
        $this->assertSame($theirLink->id, $other->attribution_link_id);
        $this->assertSame(OutboundEmail::SOURCE_NEWSLETTER, $other->attribution_source_type);
        $this->assertSame($newsletter->id, $other->attribution_source_id);
        $this->assertSame($theirLink->id, $otherCheckout->fresh()?->attribution['link_id'] ?? null);
    }

    public function test_email_links_are_in_the_prune_list(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) ($event->command ?? ''), 'model:prune'));

        $this->assertNotNull($event);
        $this->assertStringContainsString(EmailLink::class, str_replace('\\\\', '\\', (string) $event->command));
    }

    public function test_erase_removes_marketing_data_and_keeps_orders_and_the_account(): void
    {
        $user = $this->ana();
        $address = Address::factory()->create(['user_id' => $user->id]);
        $order = Order::query()->where('order_number', '2026-0042')->firstOrFail();
        $before = $order->only(['email', 'customer_name', 'phone', 'shipping_address', 'status', 'payment_status', 'total_cents']);

        // De outra pessoa: fica.
        NewsletterSubscription::factory()->create(['email' => 'bia@exemplo.pt']);
        OutboundEmail::factory()->create(['email' => 'bia@exemplo.pt']);
        ContactNote::query()->create(['email' => 'bia@exemplo.pt', 'body' => 'Outra.']);

        $this->actingAs($this->owner());
        $this->privacy()->erase('ana@exemplo.pt');

        $this->assertDatabaseMissing('newsletter_subscriptions', ['email' => 'ana@exemplo.pt']);
        $this->assertDatabaseMissing('contact_notes', ['email' => 'ana@exemplo.pt']);
        $this->assertDatabaseMissing('outbound_emails', ['email' => 'ana@exemplo.pt']);

        $this->assertDatabaseHas('newsletter_subscriptions', ['email' => 'bia@exemplo.pt']);
        $this->assertDatabaseHas('outbound_emails', ['email' => 'bia@exemplo.pt']);
        $this->assertDatabaseHas('contact_notes', ['email' => 'bia@exemplo.pt']);

        $suppression = EmailSuppression::query()->where('email_hash', Suppressions::hash('ana@exemplo.pt'))->sole();
        $this->assertSame(EmailSuppression::REASON_ERASURE, $suppression->reason);
        $this->assertNull($suppression->email);

        // A conta e a morada ficam; a base de clientes fica desligada.
        $this->assertNotNull($user->fresh()?->marketing_opt_out_at);
        $this->assertNotNull($address->fresh());

        // A encomenda fica igual: e registo fiscal.
        $this->assertSame($before, $order->fresh()?->only(array_keys($before)));

        // Apagar duas vezes nao faz mal, e a data da recusa nao muda.
        $optOut = $user->fresh()?->marketing_opt_out_at;
        $this->travel(1)->days();
        $this->privacy()->erase('ana@exemplo.pt');
        $this->assertEquals($optOut, $user->fresh()?->marketing_opt_out_at);
        $this->assertSame(1, EmailSuppression::query()->where('email_hash', Suppressions::hash('ana@exemplo.pt'))->count());
    }

    public function test_erase_clears_the_waitlist_and_disables_unused_personal_codes(): void
    {
        NotifySubscription::query()->create(['email' => 'ana@exemplo.pt']);
        NotifySubscription::query()->create(['email' => 'bia@exemplo.pt']);

        $unused = PromoCode::factory()->create(['channel' => PromoCode::CHANNEL_WELCOME, 'email' => 'ana@exemplo.pt']);
        $used = PromoCode::factory()->create(['channel' => PromoCode::CHANNEL_REPEAT, 'email' => 'ana@exemplo.pt']);
        $public = PromoCode::factory()->create(['email' => null]);
        $others = PromoCode::factory()->create(['channel' => PromoCode::CHANNEL_WELCOME, 'email' => 'bia@exemplo.pt']);

        $order = Order::factory()->paid()->create(['email' => 'ana@exemplo.pt']);
        PromoCodeRedemption::query()->create([
            'promo_code_id' => $used->id,
            'order_id' => $order->id,
            'email' => 'ana@exemplo.pt',
            'discount_cents' => 500,
        ]);
        $offer = RepeatOffer::query()->create([
            'order_id' => $order->id,
            'promo_code_id' => $used->id,
            'email' => 'ana@exemplo.pt',
            'sent_at' => now(),
        ]);

        $this->privacy()->erase('ana@exemplo.pt');

        $this->assertDatabaseMissing('notify_subscriptions', ['email' => 'ana@exemplo.pt']);
        $this->assertDatabaseHas('notify_subscriptions', ['email' => 'bia@exemplo.pt']);

        $this->assertFalse($unused->fresh()?->is_active);
        $this->assertTrue($used->fresh()?->is_active);
        $this->assertTrue($public->fresh()?->is_active);
        $this->assertTrue($others->fresh()?->is_active);

        // A oferta e o uso do codigo estao ligados a uma encomenda: ficam.
        $this->assertNotNull($offer->fresh());
        $this->assertDatabaseHas('promo_code_redemptions', ['promo_code_id' => $used->id]);
    }

    public function test_automation_runs_are_exported_and_erased(): void
    {
        $run = AutomationRun::factory()->create([
            'automation' => 'care_tips',
            'subject_type' => 'order',
            'subject_id' => 42,
            'email' => 'ana@exemplo.pt',
            'family' => EmailFamily::CUSTOMER,
            'created_at' => '2026-11-20 10:00:00',
        ]);
        OutboundEmail::factory()->create([
            'email' => 'ana@exemplo.pt',
            'family' => EmailFamily::CUSTOMER,
            'kind' => 'care_tips',
            'source_type' => OutboundEmail::SOURCE_AUTOMATION,
            'source_id' => $run->id,
            'automation_run_id' => $run->id,
        ]);
        AutomationRun::factory()->create(['email' => 'ana@exemplo.pt', 'automation' => 'abandoned_payment', 'family' => null, 'skip_reason' => 'no_base', 'created_at' => '2026-11-21 10:00:00']);
        $others = AutomationRun::factory()->create(['email' => 'bia@exemplo.pt']);

        $export = $this->privacy()->export('Ana@Exemplo.pt');

        $this->assertCount(2, $export['automation_runs']);
        $this->assertSame('care_tips', $export['automation_runs'][0]['automation']);
        $this->assertSame('order', $export['automation_runs'][0]['subject_type']);
        $this->assertSame(1, $export['automation_runs'][0]['step']);
        $this->assertSame(EmailFamily::CUSTOMER, $export['automation_runs'][0]['family']);
        $this->assertStringStartsWith('2026-11-20T10:00:00', (string) $export['automation_runs'][0]['created_at']);
        $this->assertSame('no_base', $export['automation_runs'][1]['skip_reason']);

        $this->privacy()->erase('ana@exemplo.pt');

        $this->assertDatabaseMissing('automation_runs', ['email' => 'ana@exemplo.pt']);
        $this->assertDatabaseMissing('outbound_emails', ['email' => 'ana@exemplo.pt']);
        $this->assertModelExists($others);
    }

    public function test_product_views_are_exported_and_erased(): void
    {
        $ana = User::factory()->create(['email' => 'ana@exemplo.pt']);
        $bia = User::factory()->create(['email' => 'bia@exemplo.pt']);
        $vase = Product::factory()->create(['name' => 'Vaso Ondas']);
        $other = Product::factory()->create(['name' => 'Marcador']);
        ProductView::query()->create(['user_id' => $ana->id, 'product_id' => $vase->id, 'views' => 3, 'first_viewed_at' => '2026-12-01 10:00:00', 'last_viewed_at' => '2026-12-03 11:00:00']);
        ProductView::query()->create(['user_id' => $ana->id, 'product_id' => $other->id, 'views' => 1, 'first_viewed_at' => '2026-12-02 10:00:00', 'last_viewed_at' => '2026-12-02 10:00:00']);
        $bias = ProductView::query()->create(['user_id' => $bia->id, 'product_id' => $vase->id, 'views' => 9, 'first_viewed_at' => '2026-12-01 10:00:00', 'last_viewed_at' => '2026-12-01 10:00:00']);

        $export = $this->privacy()->export('Ana@Exemplo.pt');

        // So o produto, as visitas e as datas, e so as dela.
        $this->assertCount(2, $export['product_views']);
        $this->assertSame(['product', 'views', 'first_viewed_at', 'last_viewed_at'], array_keys($export['product_views'][0]));
        $this->assertSame('Vaso Ondas', $export['product_views'][0]['product']);
        $this->assertSame(3, $export['product_views'][0]['views']);
        $this->assertStringStartsWith('2026-12-01T10:00:00', (string) $export['product_views'][0]['first_viewed_at']);
        $this->assertStringStartsWith('2026-12-03T11:00:00', (string) $export['product_views'][0]['last_viewed_at']);
        $this->assertSame([], $this->privacy()->export('ninguem@exemplo.pt')['product_views']);

        $this->privacy()->erase('ana@exemplo.pt');

        // As visitas saem, a conta fica, e as de outra pessoa tambem.
        $this->assertSame(0, ProductView::query()->where('user_id', $ana->id)->count());
        $this->assertModelExists($ana);
        $this->assertModelExists($bias);
    }

    public function test_the_export_survives_a_soft_deleted_product(): void
    {
        $ana = User::factory()->create(['email' => 'ana@exemplo.pt']);
        $gone = Product::factory()->create(['name' => 'Vaso Antigo']);
        ProductView::query()->create(['user_id' => $ana->id, 'product_id' => $gone->id, 'views' => 2, 'first_viewed_at' => '2026-12-01 10:00:00', 'last_viewed_at' => '2026-12-02 10:00:00']);
        $gone->delete();

        $export = $this->privacy()->export('ana@exemplo.pt');

        $this->assertCount(1, $export['product_views']);
        $this->assertSame('Vaso Antigo', $export['product_views'][0]['product']);
    }

    public function test_staff_cannot_be_erased_here(): void
    {
        User::factory()->admin()->create(['email' => 'rita@exemplo.pt']);
        User::factory()->production()->create(['email' => 'joao@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'rita@exemplo.pt']);

        foreach (['RITA@exemplo.pt', 'joao@exemplo.pt'] as $email) {
            try {
                $this->privacy()->erase($email);
                $this->fail('Uma conta da equipa nao se apaga aqui.');
            } catch (ValidationException) {
                // esperado
            }
        }

        $this->assertDatabaseHas('newsletter_subscriptions', ['email' => 'rita@exemplo.pt']);
        $this->assertDatabaseCount('email_suppressions', 0);

        // Pela rota tambem: volta com o erro e nao apaga nada.
        $this->actingAs($this->owner())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.marketing.contacts.destroy', ContactKey::encode('rita@exemplo.pt')))
            ->assertSessionHasErrors('email');

        $this->assertDatabaseHas('newsletter_subscriptions', ['email' => 'rita@exemplo.pt']);
        $this->assertDatabaseCount('email_suppressions', 0);
    }

    public function test_only_the_owner_with_a_recent_password_can_erase(): void
    {
        $this->ana();
        $url = route('admin.marketing.contacts.destroy', ContactKey::encode('ana@exemplo.pt'));

        $this->delete($url)->assertRedirect('/login');

        $owner = $this->owner();

        // O dono sem a password confirmada ha pouco: vai confirmar primeiro.
        // Antes dos outros: o `withSession` fica na sessao do teste.
        $this->actingAs($owner)->delete($url)->assertRedirect(route('password.confirm'));

        $this->actingAs(User::factory()->production()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete($url)
            ->assertForbidden();

        // Um admin que nao e o dono, mesmo com a password confirmada.
        $this->actingAs(User::factory()->admin()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete($url)
            ->assertForbidden();

        $this->assertDatabaseHas('newsletter_subscriptions', ['email' => 'ana@exemplo.pt']);
        $this->assertDatabaseCount('email_suppressions', 0);

        Log::spy();

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete($url)
            ->assertRedirect(route('admin.clientes.index'));

        $this->assertDatabaseMissing('newsletter_subscriptions', ['email' => 'ana@exemplo.pt']);
        $this->assertDatabaseHas('orders', ['order_number' => '2026-0042', 'email' => 'ana@exemplo.pt']);

        // O log leva o hash e quem apagou, nunca o email.
        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context) use ($owner): bool {
            return $context === ['email_hash' => Suppressions::hash('ana@exemplo.pt'), 'user_id' => $owner->id]
                && ! str_contains($message, 'ana');
        })->once();
    }

    public function test_a_new_confirmed_subscription_lifts_an_erasure_but_not_a_complaint(): void
    {
        $suppressions = app(Suppressions::class);
        $subscriptions = app(Subscriptions::class);

        // Pelo link do email (confirm).
        $suppressions->suppress('ana@exemplo.pt', EmailSuppression::REASON_COMPLAINT);
        $this->privacy()->erase('ana@exemplo.pt');

        Mail::fake();
        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_LOGIN_LINK);
        $token = '';
        Mail::assertQueued(NewsletterConfirmationMail::class, function ($mail) use (&$token): bool {
            $token = basename($mail->confirmUrl);

            return true;
        });

        // So pedir nao chega: a supressao fica ate confirmar.
        $this->assertDatabaseHas('email_suppressions', ['email_hash' => Suppressions::hash('ana@exemplo.pt'), 'reason' => EmailSuppression::REASON_ERASURE]);

        $this->assertNotNull($subscriptions->confirm($token));

        $this->assertSame(EmailSuppression::REASON_COMPLAINT, $suppressions->reasonFor('ana@exemplo.pt'));
        $this->assertDatabaseMissing('email_suppressions', ['reason' => EmailSuppression::REASON_ERASURE]);

        // Por um email ja provado (subscribeVerified).
        $suppressions->suppress('bia@exemplo.pt', EmailSuppression::REASON_COMPLAINT);
        $this->privacy()->erase('bia@exemplo.pt');

        $subscriptions->subscribeVerified('Bia@Exemplo.pt', NewsletterSubscription::SOURCE_GOOGLE);

        $this->assertSame(EmailSuppression::REASON_COMPLAINT, $suppressions->reasonFor('bia@exemplo.pt'));
        $this->assertDatabaseMissing('email_suppressions', ['reason' => EmailSuppression::REASON_ERASURE]);
    }

    /** Um carrinho de visitante com o email e o consentimento dados. */
    private function reminderCart(string $email, bool $wantsReminder = true): Cart
    {
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->create(['qty' => 2]);
        app(CartEmail::class)->remember($cart, $email, $wantsReminder, 'pt');

        return $cart->fresh();
    }

    public function test_export_inclui_carrinhos_e_provas(): void
    {
        $cart = $this->reminderCart('Visitante@Exemplo.pt');
        $other = $this->reminderCart('outra@exemplo.pt');

        $export = $this->privacy()->export(' visitante@exemplo.PT ');

        $this->assertCount(1, $export['carts']);
        $this->assertSame('granted', $export['carts'][0]['consent']);
        // A coluna da rota (b) ja nao se grava: so os carrinhos antigos a tem.
        $this->assertNull($export['carts'][0]['reminder_mode']);
        $this->assertSame($cart->email_at?->format(DATE_ATOM), $export['carts'][0]['email_at']);
        $this->assertCount(1, $export['carts'][0]['lines']);
        $this->assertSame(2, $export['carts'][0]['lines'][0]['qty']);

        $this->assertCount(1, $export['reminder_consents']);
        $this->assertSame('granted', $export['reminder_consents'][0]['action']);
        $this->assertSame(2, $export['reminder_consents'][0]['text_version']);
        $this->assertSame('checkout', $export['reminder_consents'][0]['source']);
        $this->assertSame('pt', $export['reminder_consents'][0]['locale']);
        $this->assertFalse($export['reminder_consents'][0]['verified']);
        $this->assertArrayHasKey('created_at', $export['reminder_consents'][0]);
        $this->assertFalse($export['reminder_opt_out']);

        // "Nao quero mais lembretes": so o hash, mas o export diz que existe.
        ReminderOptOut::add('visitante@exemplo.pt');
        $this->assertTrue($this->privacy()->export('Visitante@Exemplo.pt')['reminder_opt_out']);

        // Nada de outras pessoas: nem o carrinho nem as provas delas.
        $this->assertStringNotContainsString('outra@exemplo.pt', (string) json_encode($export));
        $this->assertNotNull($other->email);
    }

    public function test_erase_limpa_o_email_do_carrinho_e_as_provas(): void
    {
        $cart = $this->reminderCart('visitante@exemplo.pt');
        // Um carrinho antigo ainda tem a coluna da rota (b).
        Cart::query()->whereKey($cart->id)->toBase()->update(['reminder_mode' => 'opt_in']);
        $other = $this->reminderCart('outra@exemplo.pt');
        $updatedAt = $cart->updated_at;
        $this->assertNotNull($cart->reminder_consent_id);
        ReminderOptOut::add('visitante@exemplo.pt');

        $this->travel(2)->hours();
        $this->privacy()->erase('Visitante@exemplo.pt');
        // Duas vezes nao faz mal.
        $this->privacy()->erase('visitante@exemplo.pt');

        $cart = $cart->fresh();
        $this->assertNull($cart->email);
        $this->assertNull($cart->email_at);
        $this->assertNull($cart->reminder_consent_id);
        $this->assertNull($cart->reminder_mode);
        // O `updated_at` quer dizer "o cliente mexeu no carrinho": nao muda.
        $this->assertEquals($updatedAt, $cart->updated_at);

        // R10: nenhuma prova do email sobrevive, nem carrinho com ele ou com o apontador.
        $this->assertSame(0, CartReminderConsent::query()->where('email', 'visitante@exemplo.pt')->count());
        $this->assertSame(0, Cart::query()->where('email', 'visitante@exemplo.pt')->count());
        $this->assertSame(0, Cart::query()->where('id', $cart->id)->whereNotNull('reminder_consent_id')->count());
        // R14: o pedido de "nao quero lembretes" e uma oposicao: o hash fica.
        $this->assertTrue(ReminderOptOut::blocks('visitante@exemplo.pt'));
        $this->assertSame(1, ReminderOptOut::query()->count());

        // A erasure ja bloqueia os lembretes.
        $this->assertNotNull(app(Suppressions::class)->erasedAt('visitante@exemplo.pt'));

        // O de outra pessoa fica.
        $this->assertSame('outra@exemplo.pt', $other->fresh()->email);
        $this->assertNotNull($other->fresh()->reminder_consent_id);
        $this->assertSame(1, CartReminderConsent::query()->where('email', 'outra@exemplo.pt')->count());
    }
}
