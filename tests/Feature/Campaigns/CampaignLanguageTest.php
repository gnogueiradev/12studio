<?php

namespace Tests\Feature\Campaigns;

use App\Campaigns\CampaignAudience;
use App\Campaigns\CampaignType;
use App\Email\Locale\LocalizedEmails;
use App\Mail\NewsletterMail;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\ProductTranslation;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\NewsletterSender;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mime\Email;
use Tests\Feature\Alerts\FakesDiscord;
use Tests\Feature\Newsletter\ScriptedTransport;
use Tests\TestCase;

/**
 * Uma campanha com lingua so vai a quem tem essa lingua e sai toda nela; sem
 * lingua, vai a todos em portugues, como sempre. A lingua e a escolha do dono:
 * o interruptor dos emails noutras linguas nao conta.
 */
class CampaignLanguageTest extends TestCase
{
    use FakesDiscord;
    use RefreshDatabase;

    private ScriptedTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->transport = new ScriptedTransport;
        Mail::extend('scripted', fn (): ScriptedTransport => $this->transport);
        config(['mail.mailers.scripted' => ['transport' => 'scripted'], 'mail.default' => 'scripted']);

        $this->fakeDiscord();
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'es', 'en', 'fr']);
    }

    private function sender(): NewsletterSender
    {
        return app(NewsletterSender::class);
    }

    /** @param  array<string, mixed>  $attributes */
    private function campaign(array $attributes = []): Newsletter
    {
        return Newsletter::factory()->create([
            'type' => CampaignType::NEWSLETTER,
            'subject' => 'Novidades',
            ...$attributes,
        ]);
    }

    private function subscriber(string $email, ?string $locale): NewsletterSubscription
    {
        return NewsletterSubscription::factory()->create(['email' => $email, 'locale' => $locale]);
    }

    /** @return list<string> */
    private function recipients(Newsletter $campaign): array
    {
        $emails = app(CampaignAudience::class)->recipients($campaign)
            ->map(fn (array $recipient): string => $recipient['email'])
            ->all();
        sort($emails);

        return $emails;
    }

    private function sentTo(string $email): Email
    {
        return collect($this->transport->sent)->sole(fn (Email $sent): bool => $sent->getTo()[0]->getAddress() === $email);
    }

    /** Um produto com o nome em ingles e duas variantes de precos diferentes. */
    private function vase(): Product
    {
        $product = Product::factory()->create(['name' => 'Vaso Geométrico', 'slug' => 'vaso-geometrico']);
        ProductTranslation::query()->create(['product_id' => $product->id, 'locale' => 'en', 'name' => 'Geometric Vase']);
        Variant::factory()->for($product)->create(['price_cents' => 1500, 'stock' => 3, 'is_default' => true]);
        Variant::factory()->for($product)->create(['price_cents' => 2500, 'stock' => 3]);

        return $product;
    }

    public function test_a_campaign_without_language_goes_to_everyone_in_portuguese_as_before(): void
    {
        $this->subscriber('ana@exemplo.pt', 'en');
        $this->subscriber('rui@exemplo.pt', null);
        $this->subscriber('lea@exemplo.pt', 'fr');
        $vase = $this->vase();
        $campaign = $this->campaign(['sections' => [['type' => 'products', 'product_ids' => [$vase->id]]]]);

        $this->assertNull($campaign->locale);
        $this->sender()->start($campaign);
        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt', 'lea@exemplo.pt', 'rui@exemplo.pt'], $this->recipients($campaign));
        $this->assertSame(3, $campaign->refresh()->recipients_count);
        $this->assertSame([null], $campaign->deliveries()->pluck('locale')->unique()->values()->all());

        $html = (string) $this->sentTo('ana@exemplo.pt')->getHtmlBody();
        $this->assertStringContainsString('Vaso Geométrico', $html);
        $this->assertStringContainsString('desde', $html);
        $this->assertStringNotContainsString('/en/', $html);
        $this->assertStringContainsString('lang="pt"', $html);
    }

    public function test_an_english_campaign_goes_only_to_english_recipients_and_renders_in_english(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt', 'en');
        $this->subscriber('rui@exemplo.pt', null);
        $this->subscriber('lea@exemplo.pt', 'fr');
        $vase = $this->vase();
        $campaign = $this->campaign([
            'locale' => 'en',
            'sections' => [['type' => 'products', 'product_ids' => [$vase->id]]],
        ]);

        $this->sender()->start($campaign);

        $campaign->refresh();
        $this->assertSame(1, $campaign->recipients_count);
        $row = $campaign->deliveries()->sole();
        $this->assertSame('ana@exemplo.pt', $row->email);
        $this->assertSame('en', $row->locale);

        // O HTML congelado ja e o ingles.
        $this->assertStringContainsString('Geometric Vase', (string) $campaign->html);

        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $email = $this->sentTo('ana@exemplo.pt');
        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();
        $app = rtrim((string) config('app.url'), '/');

        $this->assertStringContainsString('lang="en"', $html);
        $this->assertStringContainsString('Geometric Vase', $html);
        // A frase inteira ("desde" em ingles), com o dinheiro em ingles.
        $this->assertStringContainsString('from €15.00', $html);
        $this->assertStringContainsString($app.'/en/produtos/vaso-geometrico', $html);
        $this->assertStringNotContainsString('Vaso Geométrico', $html);
        $this->assertStringContainsString('unsubscribe here', $html);
        $this->assertStringContainsString($app.'/en/newsletter/sair/'.$ana->id.'?', html_entity_decode($html));
        $this->assertStringContainsString($app.'/en/email/preferencias/'.$ana->id.'?', html_entity_decode($html));
        $this->assertStringContainsString('Unsubscribe here', $text);

        // O `List-Unsubscribe` fica sem prefixo.
        $header = (string) $email->getHeaders()->get('List-Unsubscribe')?->getBodyAsString();
        $this->assertStringContainsString($app.'/newsletter/sair/'.$ana->id.'?', $header);
        $this->assertStringNotContainsString('/en/', $header);

        $this->assertSame(OutboundEmail::STATUS_SENT, $campaign->deliveries()->sole()->status);
    }

    public function test_a_campaign_ignores_the_switch_for_emails_in_other_languages(): void
    {
        $this->assertFalse(app(LocalizedEmails::class)->enabled());

        $this->subscriber('ana@exemplo.pt', 'en');
        $campaign = $this->campaign(['locale' => 'en']);

        $this->sender()->start($campaign);
        $this->sender()->sendBatch();

        $this->assertStringContainsString('lang="en"', (string) $this->sentTo('ana@exemplo.pt')->getHtmlBody());
    }

    public function test_a_portuguese_campaign_includes_people_without_a_language(): void
    {
        $this->subscriber('ana@exemplo.pt', 'pt');
        $this->subscriber('rui@exemplo.pt', null);
        $this->subscriber('lea@exemplo.pt', 'fr');
        // Uma lingua que a loja desligou conta como sem lingua.
        $this->subscriber('ze@exemplo.pt', 'es');
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'fr']);

        $campaign = $this->campaign(['locale' => 'pt']);

        $this->assertSame(['ana@exemplo.pt', 'rui@exemplo.pt', 'ze@exemplo.pt'], $this->recipients($campaign));

        $this->sender()->start($campaign);

        $this->assertSame('pt', $campaign->deliveries()->first()?->locale);
    }

    public function test_the_language_falls_back_to_the_account_language_by_email(): void
    {
        // Sem lingua na inscricao, vale a da conta com o mesmo email.
        $this->subscriber('ana@exemplo.pt', null);
        User::factory()->create(['email' => ' Ana@Exemplo.pt ', 'locale' => 'en']);
        $this->subscriber('rui@exemplo.pt', 'fr');
        User::factory()->create(['email' => 'rui@exemplo.pt', 'locale' => 'en']);

        $this->assertSame(['ana@exemplo.pt'], $this->recipients($this->campaign(['locale' => 'en'])));
        $this->assertSame(['rui@exemplo.pt'], $this->recipients($this->campaign(['locale' => 'fr'])));
    }

    public function test_the_language_is_resolved_with_a_constant_number_of_queries(): void
    {
        foreach (range(1, 30) as $i) {
            $this->subscriber("pessoa{$i}@exemplo.pt", $i % 2 === 0 ? 'en' : null);
        }

        $campaign = $this->campaign(['locale' => 'en']);

        // Uma volta para aquecer (as definicoes leem-se uma vez).
        $this->recipients($campaign);

        DB::enableQueryLog();
        $this->assertCount(15, $this->recipients($campaign));
        $few = count(DB::getQueryLog());
        DB::flushQueryLog();

        foreach (range(31, 90) as $i) {
            $this->subscriber("pessoa{$i}@exemplo.pt", $i % 2 === 0 ? 'en' : null);
        }

        DB::flushQueryLog();
        $this->assertCount(45, $this->recipients($campaign));
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($few, $many);
    }

    public function test_the_recipients_sentence_mentions_the_language(): void
    {
        $this->subscriber('ana@exemplo.pt', 'en');
        $this->subscriber('rui@exemplo.pt', null);
        $audience = app(CampaignAudience::class);

        $english = $this->campaign(['locale' => 'en']);
        $this->assertSame('Vai para 1 pessoa em inglês agora.', $audience->sentence($audience->estimate($english), null, $english->locale));

        $portuguese = $this->campaign(['locale' => 'pt']);
        $this->assertSame('Vai para 1 pessoa em português agora.', $audience->sentence($audience->estimate($portuguese), null, $portuguese->locale));

        // Sem lingua, a frase de sempre.
        $all = $this->campaign();
        $this->assertSame('Vai para 2 pessoas agora.', $audience->sentence($audience->estimate($all), null, $all->locale));

        $at = CarbonImmutable::parse('2026-12-12 10:00:00');
        $this->assertStringContainsString('pessoa em francês, sábado', $audience->sentence(['recipients' => 1, 'skipped' => ['suppressed' => 0, 'no_base' => 0]], $at, 'fr'));
    }

    public function test_the_admin_estimate_and_page_carry_the_language(): void
    {
        $admin = User::factory()->admin()->create();
        $this->subscriber('ana@exemplo.pt', 'en');
        $this->subscriber('rui@exemplo.pt', null);
        $campaign = $this->campaign(['locale' => 'en']);

        $this->actingAs($admin)
            ->get(route('admin.newsletter.edit', $campaign))
            ->assertInertia(fn ($page) => $page
                ->where('campaign.locale', 'en')
                ->where('audience.recipients', 1)
                ->where('locales', [
                    ['value' => null, 'label' => 'Todas, em português'],
                    ['value' => 'pt', 'label' => 'Português'],
                    ['value' => 'es', 'label' => 'Espanhol'],
                    ['value' => 'en', 'label' => 'Inglês'],
                    ['value' => 'fr', 'label' => 'Francês'],
                ]));

        // A contagem do painel acompanha o que ainda nao esta gravado; vazio e "todas".
        $this->actingAs($admin)
            ->getJson(route('admin.newsletter.audience', ['newsletter' => $campaign, 'locale' => '']))
            ->assertOk()
            ->assertJsonPath('recipients', 2);
        $this->actingAs($admin)
            ->getJson(route('admin.newsletter.audience', ['newsletter' => $campaign, 'locale' => 'fr']))
            ->assertOk()
            ->assertJsonPath('recipients', 0);
        $this->actingAs($admin)
            ->getJson(route('admin.newsletter.audience', $campaign))
            ->assertOk()
            ->assertJsonPath('recipients', 1);
    }

    public function test_the_backoffice_saves_and_validates_the_language(): void
    {
        $admin = User::factory()->admin()->create();
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);
        $payload = ['subject' => 'Olá', 'preheader' => '', 'sections' => []];

        $this->actingAs($admin)->post(route('admin.newsletter.store'), [...$payload, 'locale' => 'en'])->assertSessionHasNoErrors();
        $campaign = Newsletter::query()->sole();
        $this->assertSame('en', $campaign->locale);

        // Uma lingua que a loja nao tem, e uma que nem existe.
        $this->actingAs($admin)->put(route('admin.newsletter.update', $campaign), [...$payload, 'locale' => 'fr'])->assertSessionHasErrors('locale');
        $this->actingAs($admin)->put(route('admin.newsletter.update', $campaign), [...$payload, 'locale' => 'xx'])->assertSessionHasErrors('locale');
        $this->assertSame('en', $campaign->refresh()->locale);

        // Sem o campo fica a gravada; null (ou vazio) e "todas".
        $this->actingAs($admin)->put(route('admin.newsletter.update', $campaign), $payload)->assertSessionHasNoErrors();
        $this->assertSame('en', $campaign->refresh()->locale);

        $this->actingAs($admin)->put(route('admin.newsletter.update', $campaign), [...$payload, 'locale' => ''])->assertSessionHasNoErrors();
        $this->assertNull($campaign->refresh()->locale);
    }

    public function test_a_language_the_shop_no_longer_has_reaches_nobody(): void
    {
        $this->subscriber('ana@exemplo.pt', 'fr');
        $campaign = $this->campaign(['locale' => 'fr']);
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);

        $this->assertSame([], $this->recipients($campaign));
    }

    public function test_a_language_the_shop_no_longer_has_renders_without_its_prefix(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create();
        $vase = $this->vase();
        $campaign = $this->campaign(['locale' => 'fr', 'sections' => [['type' => 'products', 'product_ids' => [$vase->id]]]]);
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);

        // A pre-visualizacao: sem `/fr/` (daria 404), com os links de hoje.
        $html = $this->actingAs($admin)->get(route('admin.newsletter.preview', $campaign))->assertOk()->getContent();
        $this->assertStringNotContainsString('/fr/', (string) $html);
        $this->assertStringContainsString('/produtos/vaso-geometrico', (string) $html);

        // O teste, igual.
        $this->actingAs($admin)->post(route('admin.newsletter.test', $campaign))->assertRedirect();
        Mail::assertSent(NewsletterMail::class, function (NewsletterMail $mail): bool {
            $this->assertStringNotContainsString('/fr/', $mail->issueHtml);
            $this->assertStringContainsString('/produtos/vaso-geometrico', $mail->issueHtml);

            return true;
        });
    }

    public function test_the_editor_shows_a_saved_language_the_shop_no_longer_has_as_disabled(): void
    {
        $admin = User::factory()->admin()->create();
        $campaign = $this->campaign(['locale' => 'fr']);
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);

        $this->actingAs($admin)
            ->get(route('admin.newsletter.edit', $campaign))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('locales.2', ['value' => 'en', 'label' => 'Inglês'])
                ->where('locales.3', ['value' => 'fr', 'label' => 'Francês (desligado na loja)', 'disabled' => true])
                ->has('locales', 4));

        // Uma campanha nova, ou com uma lingua ligada, nao tem a opcao extra.
        $this->actingAs($admin)
            ->get(route('admin.newsletter.create'))
            ->assertInertia(fn (Assert $page) => $page->has('locales', 3));
    }

    public function test_a_scheduled_campaign_goes_back_to_draft_when_the_language_changes(): void
    {
        $admin = User::factory()->admin()->create();
        $this->subscriber('ana@exemplo.pt', null);
        $campaign = $this->campaign();
        $this->sender()->schedule($campaign, CarbonImmutable::parse('2026-12-12 10:00:00'));
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->refresh()->status);

        $this->actingAs($admin)->put(route('admin.newsletter.update', $campaign), [
            'subject' => $campaign->subject,
            'preheader' => '',
            'sections' => $campaign->sections,
            'locale' => 'pt',
        ])->assertSessionHasNoErrors();

        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->refresh()->status);
        $this->assertSame('pt', $campaign->locale);
    }
}
