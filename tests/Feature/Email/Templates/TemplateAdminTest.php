<?php

namespace Tests\Feature\Email\Templates;

use App\Email\Locale\LocalizedEmails;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Email\Templates\TemplateLayouts;
use App\Email\Templates\TemplateProposals;
use App\Http\Controllers\Admin\Marketing\EmailTemplateController;
use App\Marketing\ContactKey;
use App\Models\EmailTemplate;
use App\Models\EmailTemplateRevision;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SentMessage;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * O backoffice dos templates: a lista, o editor (gravar, repor, restaurar, com
 * a versao que se leu), o envio de teste e a pesquisa do "ver como".
 */
class TemplateAdminTest extends TestCase
{
    use ComparesMailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->fixMailEnvironment();
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['name' => 'Rita Admin', 'email' => 'rita@12studio.pt']);
    }

    /** @return Collection<int, SentMessage> */
    private function sentMessages(): Collection
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        assert($transport instanceof ArrayTransport);

        return $transport->messages();
    }

    public function test_production_staff_customers_and_guests_are_refused(): void
    {
        app(EmailTemplates::class)->saveLayered('order_shipped', ['subject' => 'Antes'], 0, null);
        $revision = EmailTemplateRevision::query()->sole();

        $requests = [
            ['get', route('admin.marketing.templates.index'), []],
            ['get', route('admin.marketing.templates.contacts', ['q' => 'ana']), []],
            ['get', route('admin.marketing.templates.edit', 'order_shipped'), []],
            ['put', route('admin.marketing.templates.update', 'order_shipped'), ['version' => 1, 'subject' => 'Depois']],
            ['post', route('admin.marketing.templates.reset', 'order_shipped'), ['version' => 1]],
            ['post', route('admin.marketing.templates.layout.reset', 'order_shipped'), ['version' => 1]],
            ['post', route('admin.marketing.templates.restore', ['key' => 'order_shipped', 'revision' => $revision->id]), ['version' => 1]],
            ['get', route('admin.marketing.templates.preview', 'order_shipped'), []],
            ['post', route('admin.marketing.templates.test', 'order_shipped'), []],
        ];

        foreach ($requests as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertRedirect('/login');
        }

        $production = User::factory()->production()->create();
        foreach ($requests as [$method, $url, $data]) {
            $this->actingAs($production)->{$method}($url, $data)->assertForbidden();
        }

        // Um cliente na guarda `web` sai dela (EnsureAccountUsable) e segue
        // como visitante: volta ao login.
        $customer = User::factory()->create();
        foreach ($requests as [$method, $url, $data]) {
            $this->actingAs($customer)->{$method}($url, $data)->assertRedirect('/login');
        }

        $this->assertSame(['subject' => 'Antes'], EmailTemplate::query()->sole()->content);
        $this->assertSame(1, EmailTemplate::query()->sole()->version);
        $this->assertCount(0, $this->sentMessages());
    }

    public function test_an_unknown_key_is_404(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.marketing.templates.edit', 'nao_existe'))->assertNotFound();
        $this->actingAs($admin)->put(route('admin.marketing.templates.update', 'nao_existe'), ['version' => 0, 'subject' => 'Olá'])->assertNotFound();
        $this->actingAs($admin)->post(route('admin.marketing.templates.reset', 'nao_existe'), ['version' => 0])->assertNotFound();
        $this->actingAs($admin)->post(route('admin.marketing.templates.restore', ['key' => 'nao_existe', 'revision' => 1]), ['version' => 0])->assertNotFound();
        $this->actingAs($admin)->get(route('admin.marketing.templates.preview', 'nao_existe'))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.marketing.templates.test', 'nao_existe'))->assertNotFound();
        // Uma variante que o template nao tem, e uma chave de contacto adulterada.
        $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'order_shipped', 'variante' => 'multibanco']))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'order_shipped', 'contacto' => 'abc']))->assertNotFound();

        $this->assertDatabaseCount('email_templates', 0);
        $this->assertCount(0, $this->sentMessages());
    }

    public function test_update_saves_and_a_stale_version_shows_the_error(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.marketing.templates.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/templates/index')
                ->has('templates', 22)
                ->where('templates.2.key', 'order_shipped')
                ->where('templates.2.label', 'Encomenda enviada')
                ->where('templates.2.changed', false)
                ->has('models', 0));

        $this->actingAs($admin)
            ->from(route('admin.marketing.templates.edit', 'order_shipped'))
            ->put(route('admin.marketing.templates.update', 'order_shipped'), [
                'version' => 0,
                'subject' => 'Já vai: {{encomenda}}',
                // Um campo apagado chega como null: fica gravado vazio.
                'outro' => '',
            ])
            ->assertRedirect(route('admin.marketing.templates.edit', 'order_shipped'))
            ->assertSessionHasNoErrors();

        $template = EmailTemplate::query()->sole();
        $this->assertSame(['subject' => 'Já vai: {{encomenda}}', 'outro' => ''], $template->content);
        $this->assertSame(1, $template->version);
        $this->assertSame($admin->id, $template->updated_by);

        $this->actingAs($admin)
            ->get(route('admin.marketing.templates.edit', 'order_shipped'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/templates/edit')
                ->where('template.key', 'order_shipped')
                ->where('template.fields.0', ['name' => 'subject', 'label' => 'Assunto', 'kind' => 'line'])
                ->where('template.variables.0', ['name' => 'nome', 'label' => 'Nome do cliente', 'example' => 'Ana Silva'])
                ->where('values.subject', 'Já vai: {{encomenda}}')
                ->where('values.intro', 'Olá {{nome}}, a encomenda **{{encomenda}}** já saiu daqui.')
                ->where('values.outro', '')
                ->where('saved', ['subject' => true, 'intro' => false, 'outro' => true])
                ->where('version', 1)
                ->has('revisions', 1)
                ->where('revisions.0.author', 'Rita Admin')
                ->where('revisions.0.version', 1)
                ->where('variants', [['value' => 'default', 'label' => 'Normal']]));

        $this->actingAs($admin)
            ->get(route('admin.marketing.templates.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('templates.2.changed', true)
                ->where('templates.2.changedBy', 'Rita Admin')
                ->where('templates.2.changedAt', '2026-11-25 10:00'));

        // Outra aba leu a versao 0: recusada, e nada muda.
        $this->actingAs($admin)
            ->from(route('admin.marketing.templates.edit', 'order_shipped'))
            ->put(route('admin.marketing.templates.update', 'order_shipped'), ['version' => 0, 'subject' => 'Por cima'])
            ->assertRedirect(route('admin.marketing.templates.edit', 'order_shipped'))
            ->assertSessionHasErrors(['version' => StaleTemplateException::MESSAGE]);

        // Uma variavel fora da lista: o erro no campo.
        $this->actingAs($admin)
            ->put(route('admin.marketing.templates.update', 'order_shipped'), ['version' => 1, 'intro' => 'Olá {{codigo}}'])
            ->assertSessionHasErrors('intro');

        // Sem versao: recusado antes de chegar ao template.
        $this->actingAs($admin)
            ->put(route('admin.marketing.templates.update', 'order_shipped'), ['subject' => 'Sem versão'])
            ->assertSessionHasErrors('version');

        $template->refresh();
        $this->assertSame(['subject' => 'Já vai: {{encomenda}}', 'outro' => ''], $template->content);
        $this->assertSame(1, $template->version);
        $this->assertDatabaseCount('email_template_revisions', 1);
    }

    /**
     * O contrato de que o editor depende: so os campos que vieram ficam
     * gravados. Um campo que nao veio continua a ser o texto do catalogo.
     */
    public function test_update_with_one_field_leaves_the_others_unsaved(): void
    {
        $admin = $this->admin();
        $templates = app(EmailTemplates::class);

        $this->actingAs($admin)
            ->put(route('admin.marketing.templates.update', 'order_confirmation'), ['version' => 0, 'intro' => 'Olá, a **{{encomenda}}** ficou registada.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            ['subject' => false, 'subject_multibanco' => false, 'intro' => true, 'outro' => false],
            $templates->state('order_confirmation')['saved'],
        );

        // Uma segunda gravacao com o campo gravado e outro: o resto fica de fora.
        $this->actingAs($admin)
            ->put(route('admin.marketing.templates.update', 'order_confirmation'), [
                'version' => 1,
                'intro' => 'Olá, a **{{encomenda}}** ficou registada.',
                'outro' => 'Até breve',
            ])
            ->assertSessionHasNoErrors();

        $state = $templates->state('order_confirmation');
        $this->assertSame(['subject' => false, 'subject_multibanco' => false, 'intro' => true, 'outro' => true], $state['saved']);
        $this->assertSame('Encomenda {{encomenda}} confirmada', $state['fields']['subject']);
        $this->assertSame(['intro' => 'Olá, a **{{encomenda}}** ficou registada.', 'outro' => 'Até breve'], EmailTemplate::query()->sole()->content);
    }

    public function test_test_send_is_sent_now_to_the_admin_with_the_prefix_and_not_recorded(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->from(route('admin.marketing.templates.edit', 'order_shipped'))
            ->post(route('admin.marketing.templates.test', 'order_shipped'))
            ->assertRedirect(route('admin.marketing.templates.edit', 'order_shipped'))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Teste enviado para rita@12studio.pt.');

        // Na hora, sem fila: um exemplo por gravar nao vai para a fila.
        Queue::assertNothingPushed();

        $messages = $this->sentMessages();
        $this->assertCount(1, $messages);
        $email = $messages->first()?->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame(['rita@12studio.pt'], array_map(fn ($address) => $address->getAddress(), $email->getTo()));
        $this->assertSame('[Teste] A tua encomenda 2026-0042 seguiu viagem', $email->getSubject());
        $this->assertStringContainsString('RR123456789PT', (string) $email->getHtmlBody());
        $this->assertStringContainsString('Olá Ana Silva, a encomenda **2026-0042** já saiu daqui.', (string) $email->getTextBody());

        // A equipa nunca fica registada na caixa de saida.
        $this->assertSame(0, OutboundEmail::query()->count());
        // E o exemplo nunca foi gravado.
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);

        // A variante Multibanco tambem chega ao teste.
        $this->actingAs($admin)
            ->post(route('admin.marketing.templates.test', 'order_confirmation'), ['variante' => 'multibanco'])
            ->assertRedirect();

        $this->assertSame('[Teste] Encomenda 2026-0042: falta o pagamento', $this->sentMessages()->last()?->getOriginalMessage()->getSubject());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_the_editor_saves_and_previews_english_separately(): void
    {
        $admin = $this->admin();
        $edit = route('admin.marketing.templates.edit', ['key' => 'order_shipped', 'locale' => 'en']);

        $this->actingAs($admin)
            ->get($edit)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'en')
                ->where('locales', [
                    ['value' => 'pt', 'label' => 'Português'],
                    ['value' => 'es', 'label' => 'Espanhol'],
                    ['value' => 'en', 'label' => 'Inglês'],
                    ['value' => 'fr', 'label' => 'Francês'],
                ])
                ->where('values.subject', 'Your order {{encomenda}} is on its way')
                ->where('version', 0));

        $this->actingAs($admin)->from($edit)
            ->put(route('admin.marketing.templates.update', 'order_shipped'), ['locale' => 'en', 'version' => 0, 'subject' => 'On its way: {{encomenda}}'])
            ->assertRedirect($edit)
            ->assertSessionHasNoErrors();

        // Gravar o ingles nao toca no portugues, e cada lingua tem a sua versao.
        $english = EmailTemplate::query()->where('locale', 'en')->sole();
        $this->assertSame(['subject' => 'On its way: {{encomenda}}'], $english->content);
        $this->assertSame(1, $english->version);
        $this->assertSame(0, EmailTemplate::query()->where('locale', 'pt')->count());

        $this->actingAs($admin)
            ->get($edit)
            ->assertInertia(fn (Assert $page) => $page
                ->where('values.subject', 'On its way: {{encomenda}}')
                ->where('saved.subject', true)
                ->where('version', 1)
                ->has('revisions', 1));

        $this->actingAs($admin)
            ->get(route('admin.marketing.templates.edit', 'order_shipped'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'pt')
                ->where('values.subject', 'A tua encomenda {{encomenda}} seguiu viagem')
                ->where('version', 0)
                ->has('revisions', 0));

        // A pre-visualizacao e a de cada lingua.
        $preview = $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'order_shipped', 'locale' => 'en']));
        $preview->assertOk();
        $this->assertSame('On its way: 2026-0042', rawurldecode((string) $preview->headers->get('X-Template-Subject')));
        $this->assertSame(
            'A tua encomenda 2026-0042 seguiu viagem',
            rawurldecode((string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', 'order_shipped'))->headers->get('X-Template-Subject')),
        );

        // Repor e restaurar tambem sao so desta lingua.
        $this->actingAs($admin)->from($edit)
            ->put(route('admin.marketing.templates.update', 'order_shipped'), ['locale' => 'en', 'version' => 1, 'subject' => 'Shipped: {{encomenda}}'])
            ->assertSessionHasNoErrors();
        $first = $english->revisions()->where('version', 1)->sole();

        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.restore', ['key' => 'order_shipped', 'revision' => $first->id]), ['locale' => 'en', 'version' => 2])
            ->assertSessionHasNoErrors();
        $this->assertSame(['subject' => 'On its way: {{encomenda}}'], $english->refresh()->content);

        // Uma revisao do ingles nao se restaura no portugues.
        app(EmailTemplates::class)->saveLayered('order_shipped', ['subject' => 'Portugues'], 0, null);
        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.restore', ['key' => 'order_shipped', 'revision' => $first->id]), ['version' => 1])
            ->assertSessionHasErrors('revision');

        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.reset', 'order_shipped'), ['locale' => 'en', 'version' => 3])
            ->assertSessionHasNoErrors();
        $this->assertSame([], $english->refresh()->content);
        $this->assertSame(['subject' => 'Portugues'], EmailTemplate::query()->where('locale', 'pt')->sole()->content);

        // A lista diz que linguas tem texto gravado (o ingles foi reposto).
        $this->actingAs($admin)
            ->get(route('admin.marketing.templates.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('templates.2.key', 'order_shipped')
                ->where('templates.2.languages', ['pt'])
                ->where('templates.2.changed', true));
    }

    public function test_an_unknown_or_disabled_language_is_refused_in_the_editor(): void
    {
        $admin = $this->admin();
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);

        foreach (['xx', 'fr'] as $locale) {
            $this->actingAs($admin)->get(route('admin.marketing.templates.edit', ['key' => 'order_shipped', 'locale' => $locale]))->assertStatus(422);
            $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'order_shipped', 'locale' => $locale]))->assertStatus(422);
            $this->actingAs($admin)->post(route('admin.marketing.templates.test', 'order_shipped'), ['locale' => $locale])->assertSessionHasErrors('locale');
            $this->actingAs($admin)->put(route('admin.marketing.templates.update', 'order_shipped'), ['locale' => $locale, 'version' => 0, 'subject' => 'X'])->assertSessionHasErrors('locale');
            $this->actingAs($admin)->post(route('admin.marketing.templates.reset', 'order_shipped'), ['locale' => $locale, 'version' => 0])->assertSessionHasErrors('locale');
        }

        $this->assertDatabaseCount('email_templates', 0);
        $this->assertCount(0, $this->sentMessages());

        $this->actingAs($admin)
            ->get(route('admin.marketing.templates.edit', ['key' => 'order_shipped', 'locale' => 'en']))
            ->assertInertia(fn (Assert $page) => $page->where('locales', [
                ['value' => 'pt', 'label' => 'Português'],
                ['value' => 'en', 'label' => 'Inglês'],
            ]));
    }

    public function test_the_test_mail_goes_in_the_selected_language(): void
    {
        Queue::fake();
        $admin = $this->admin();
        app(EmailTemplates::class)->saveLayered('order_shipped', ['subject' => 'On its way: {{encomenda}}'], 0, null, 'en');

        $this->actingAs($admin)
            ->post(route('admin.marketing.templates.test', 'order_shipped'), ['locale' => 'en'])
            ->assertSessionHasNoErrors();

        $email = $this->sentMessages()->last()?->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('[Teste] On its way: 2026-0042', $email->getSubject());
        $this->assertStringContainsString('lang="en"', (string) $email->getHtmlBody());

        // Sem lingua, portugues como sempre.
        $this->actingAs($admin)->post(route('admin.marketing.templates.test', 'order_shipped'))->assertSessionHasNoErrors();
        $this->assertSame('[Teste] A tua encomenda 2026-0042 seguiu viagem', $this->sentMessages()->last()?->getOriginalMessage()->getSubject());
    }

    private function confirmed(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    }

    public function test_only_the_owner_can_switch_localized_emails_and_it_asks_for_the_password(): void
    {
        $switch = app(LocalizedEmails::class);
        $this->assertFalse($switch->enabled());

        // Sem password confirmada ha instantes: vai confirmar primeiro.
        $this->actingAs(User::factory()->owner()->create())
            ->post(route('admin.marketing.templates.languages'), ['enabled' => true])
            ->assertRedirect(route('password.confirm'));
        $this->assertFalse($switch->enabled());

        // Um admin que nao e o dono, mesmo com a password confirmada.
        $this->confirmed(User::factory()->admin()->create())
            ->post(route('admin.marketing.templates.languages'), ['enabled' => true])
            ->assertForbidden();
        $this->assertFalse($switch->enabled());

        $this->actingAs(User::factory()->production()->create())
            ->post(route('admin.marketing.templates.languages'), ['enabled' => true])
            ->assertForbidden();

        // O dono liga...
        $owner = User::factory()->owner()->create();
        $this->confirmed($owner)
            ->post(route('admin.marketing.templates.languages'), ['enabled' => true])
            ->assertRedirect(route('admin.marketing.templates.index'));
        $this->assertTrue($switch->enabled());

        $this->confirmed($owner)
            ->get(route('admin.marketing.templates.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('localized', true)
                ->where('canToggle', true));

        // ... e desliga.
        $this->confirmed($owner)
            ->post(route('admin.marketing.templates.languages'), ['enabled' => false])
            ->assertRedirect(route('admin.marketing.templates.index'));
        $this->assertFalse($switch->enabled());

        $this->confirmed($owner)
            ->post(route('admin.marketing.templates.languages'), [])
            ->assertSessionHasErrors('enabled');

        // A equipa ve o estado, sem o poder mudar.
        $this->actingAs($this->admin())
            ->get(route('admin.marketing.templates.index'))
            ->assertInertia(fn (Assert $page) => $page->where('localized', false)->where('canToggle', false));
    }

    public function test_reset_and_restore_with_versions(): void
    {
        $admin = $this->admin();
        $edit = route('admin.marketing.templates.edit', 'repeat_offer');

        // Repor sem nada gravado nao faz nada.
        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.reset', 'repeat_offer'), ['version' => 0])
            ->assertRedirect($edit)
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('email_templates', 0);

        $this->actingAs($admin)->put(route('admin.marketing.templates.update', 'repeat_offer'), ['version' => 0, 'subject' => 'Primeira {{codigo}}'])
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)->put(route('admin.marketing.templates.update', 'repeat_offer'), ['version' => 1, 'subject' => 'Segunda {{codigo}}'])
            ->assertSessionHasNoErrors();

        $template = EmailTemplate::query()->sole();
        $first = $template->revisions()->where('version', 1)->sole();

        // Repor com a versao antiga: recusado.
        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.reset', 'repeat_offer'), ['version' => 1])
            ->assertSessionHasErrors(['version' => StaleTemplateException::MESSAGE]);
        $this->assertSame(['subject' => 'Segunda {{codigo}}'], $template->refresh()->content);

        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.reset', 'repeat_offer'), ['version' => 2])
            ->assertRedirect($edit)
            ->assertSessionHasNoErrors();
        $template->refresh();
        $this->assertSame([], $template->content);
        $this->assertSame(3, $template->version);
        $this->assertSame('Obrigado pela tua compra: {{valor}} na próxima', app(EmailTemplates::class)->value('repeat_offer', 'subject'));

        // Restaurar a primeira, com a versao que se leu.
        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.restore', ['key' => 'repeat_offer', 'revision' => $first->id]), ['version' => 2])
            ->assertSessionHasErrors(['version' => StaleTemplateException::MESSAGE]);

        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.restore', ['key' => 'repeat_offer', 'revision' => $first->id]), ['version' => 3])
            ->assertRedirect($edit)
            ->assertSessionHasNoErrors();
        $template->refresh();
        $this->assertSame(['subject' => 'Primeira {{codigo}}'], $template->content);
        $this->assertSame(4, $template->version);
        $this->assertSame(4, $template->revisions()->count());

        // Uma revisao de outro template e recusada; uma que ja nao existe
        // (saiu das 20) e um erro no editor, nao o 404 do Inertia.
        app(EmailTemplates::class)->saveLayered('order_shipped', ['subject' => 'Outro'], 0, null);
        $other = EmailTemplate::query()->where('key', 'order_shipped')->sole()->revisions()->sole();

        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.restore', ['key' => 'repeat_offer', 'revision' => $other->id]), ['version' => 4])
            ->assertSessionHasErrors('revision');
        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.restore', ['key' => 'repeat_offer', 'revision' => 9999]), ['version' => 4])
            ->assertRedirect($edit)
            ->assertSessionHasErrors(['revision' => 'Esta versão já não existe.']);
        // Restaurar um template que nunca foi gravado: 404.
        $this->actingAs($admin)
            ->post(route('admin.marketing.templates.restore', ['key' => 'welcome_promo_code', 'revision' => $first->id]), ['version' => 0])
            ->assertNotFound();

        $this->assertSame(['subject' => 'Primeira {{codigo}}'], $template->refresh()->content);
        $this->assertSame(4, $template->version);
    }

    public function test_contacts_search_returns_keys_not_emails_in_urls(): void
    {
        $admin = $this->admin();
        User::factory()->create(['name' => 'Ana Silva', 'email' => 'ana@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);

        foreach (range(1, 12) as $n) {
            NewsletterSubscription::factory()->create(['email' => "lista{$n}@exemplo.pt"]);
        }

        $response = $this->actingAs($admin)
            ->getJson(route('admin.marketing.templates.contacts', ['q' => 'ana']))
            ->assertOk()
            ->assertJsonCount(1);

        $contact = $response->json(0);
        $this->assertSame('ana@exemplo.pt — Ana Silva', $contact['label']);
        $this->assertSame('ana@exemplo.pt', ContactKey::decode($contact['key']));
        $this->assertStringNotContainsString('ana', strtolower($contact['key']));
        $this->assertStringNotContainsString('@', $contact['key']);

        // No maximo 10, e sem pesquisa nao lista ninguem.
        $this->actingAs($admin)->getJson(route('admin.marketing.templates.contacts', ['q' => 'lista']))->assertJsonCount(10);
        $this->actingAs($admin)->getJson(route('admin.marketing.templates.contacts'))->assertExactJson([]);
        $this->actingAs($admin)->getJson(route('admin.marketing.templates.contacts', ['q' => ['x']]))->assertExactJson([]);

        // A chave abre o "ver como" (a pre-visualizacao recebe a chave, nunca o email).
        $this->actingAs($admin)
            ->get(route('admin.marketing.templates.preview', ['key' => 'order_shipped', 'contacto' => $contact['key']]))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1');
    }

    /** A proposta do `template_save` (MCP): o `preview_url`, so para admins com sessao. */
    private function proposal(string $token = 'ProPosta1234567890abcdefghijklmnopqrstuv', string $subject = 'Assunto proposto'): string
    {
        TemplateProposals::put($token, [
            'key' => 'abandoned_cart',
            'locale' => 'pt',
            'fields' => ['subject' => $subject],
            'layout' => TemplateLayouts::clean('abandoned_cart', [
                ['type' => 'heading', 'text' => 'Layout proposto'],
                ['type' => 'cart_items'],
                ['type' => 'recover_button'],
            ]),
            'replace_layout' => true,
        ]);

        return route('admin.marketing.templates.proposal', $token);
    }

    public function test_the_proposal_page_shows_the_proposed_html_to_admins_only(): void
    {
        $url = $this->proposal();

        $this->get($url)->assertRedirect('/login');

        $admin = $this->admin();
        $response = $this->actingAs($admin)->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Template-Subject', rawurlencode('Assunto proposto'))
            // A faixa diz o que e; o email vai num iframe sem scripts.
            ->assertSee('Proposta por gravar — Carrinho abandonado · Português · Assunto: Assunto proposto')
            ->assertSee('<iframe class="proposal-frame" title="Email proposto" sandbox="allow-same-origin" srcdoc="', false)
            ->assertSee('Layout proposto')
            ->assertSee('Vaso Geométrico');

        // O HTML do email so existe escapado, dentro do `srcdoc`.
        $html = (string) $response->getContent();
        preg_match('/srcdoc="([^"]*)"/', $html, $srcdoc);
        $this->assertNotEmpty($srcdoc[1] ?? '');
        $this->assertStringNotContainsString('<table', $html);
        $email = html_entity_decode($srcdoc[1], ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString('<table', $email);
        $this->assertStringContainsString('Layout proposto', $email);

        $this->actingAs(User::factory()->production()->create())->get($url)->assertForbidden();

        // Ver nao grava nada.
        $this->assertDatabaseCount('email_templates', 0);
    }

    public function test_a_gone_or_expired_proposal_is_a_404_with_a_message(): void
    {
        $admin = $this->admin();
        $url = $this->proposal();

        $this->travel(11)->minutes();

        $this->actingAs($admin)->get($url)
            ->assertNotFound()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Esta proposta já não está disponível. Pede ao Claude uma nova pré-visualização.')
            ->assertDontSee('Layout proposto')
            ->assertDontSee('<iframe', false);
        $this->assertSame('Esta proposta já não está disponível. Pede ao Claude uma nova pré-visualização.', EmailTemplateController::PROPOSAL_GONE);

        // Esquecida (o segundo passo do `template_save`), ou que nunca existiu.
        $url = $this->proposal('OutraProposta1234567890abcdefghijklmnopq');
        TemplateProposals::forget('OutraProposta1234567890abcdefghijklmnopq');
        $this->actingAs($admin)->get($url)->assertNotFound()->assertSee(EmailTemplateController::PROPOSAL_GONE);
        $this->actingAs($admin)->get(route('admin.marketing.templates.proposal', 'naoexiste'))->assertNotFound()->assertSee(EmailTemplateController::PROPOSAL_GONE);
    }

    public function test_the_proposal_banner_escapes_the_subject(): void
    {
        $url = $this->proposal(subject: 'Olá <img src=x onerror=alert(1)> "aspas"');

        $this->actingAs($this->admin())->get($url)
            ->assertOk()
            ->assertSee('Assunto: Olá <img src=x onerror=alert(1)> "aspas"')
            ->assertDontSee('<img src=x', false);
    }

    /** @return list<array<string, mixed>> */
    private function careLayout(string $heading = 'Olá'): array
    {
        return TemplateLayouts::clean('care_tips', [
            ['type' => 'title'],
            ['type' => 'heading', 'text' => $heading],
            ['type' => 'intro'],
            ['type' => 'outro'],
        ]);
    }

    public function test_the_editor_says_whether_the_template_has_its_own_layout(): void
    {
        $admin = $this->admin();
        $edit = route('admin.marketing.templates.edit', 'care_tips');

        $this->actingAs($admin)->get($edit)
            ->assertInertia(fn (Assert $page) => $page->where('hasLayout', false));

        $templates = app(EmailTemplates::class);
        $templates->saveLayered('care_tips', ['intro' => 'Antes'], 0, null);
        $templates->saveLayered('care_tips', [], 1, null, 'pt', $this->careLayout(), true);
        $templates->saveLayered('care_tips', ['intro' => 'Depois'], 2, null);
        $templates->saveLayered('care_tips', [], 3, null, 'pt', $this->careLayout('Outro'), true);
        $templates->saveLayered('care_tips', [], 4, null, 'pt', null, true);

        // Sem layout agora: `hasLayout` e falso e as revisoes dizem onde ele mudou
        // (da mais nova para a mais antiga: sem, mudou, igual, mudou, sem).
        $this->actingAs($admin)->get($edit)
            ->assertInertia(fn (Assert $page) => $page
                ->where('hasLayout', false)
                ->where('revisions.0.layoutChanged', true)
                ->where('revisions.1.layoutChanged', true)
                ->where('revisions.2.layoutChanged', false)
                ->where('revisions.3.layoutChanged', true)
                ->where('revisions.4.layoutChanged', false));

        $templates->saveLayered('care_tips', [], 5, null, 'pt', $this->careLayout(), true);

        $this->actingAs($admin)->get($edit)
            ->assertInertia(fn (Assert $page) => $page
                ->where('hasLayout', true)
                ->where('revisions.0.layoutChanged', true));

        // Cada lingua tem o seu layout: o ingles nao tem.
        $this->actingAs($admin)->get(route('admin.marketing.templates.edit', ['key' => 'care_tips', 'locale' => 'en']))
            ->assertInertia(fn (Assert $page) => $page->where('hasLayout', false));
    }

    public function test_reset_layout_removes_the_layout_keeps_the_texts_and_shows_the_toast(): void
    {
        $admin = $this->admin();
        $edit = route('admin.marketing.templates.edit', 'care_tips');
        $templates = app(EmailTemplates::class);
        $templates->saveLayered('care_tips', ['intro' => 'Fica'], 0, null, 'pt', $this->careLayout(), true);
        $url = route('admin.marketing.templates.layout.reset', 'care_tips');

        // Versao antiga: o erro de versao de sempre, e o layout fica.
        $this->actingAs($admin)->from($edit)
            ->post($url, ['version' => 0])
            ->assertRedirect($edit)
            ->assertSessionHasErrors(['version' => StaleTemplateException::MESSAGE]);
        $this->assertNotNull($templates->state('care_tips')['layout']);

        $this->actingAs($admin)->from($edit)
            ->post($url, ['version' => 1])
            ->assertRedirect($edit)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('inertia.flash_data.toast.message', 'Layout reposto.');

        $state = $templates->state('care_tips');
        $this->assertNull($state['layout']);
        $this->assertSame('Fica', $state['fields']['intro']);
        $this->assertSame(2, $state['version']);

        // Sem layout, repor de novo nao cria versao.
        $this->actingAs($admin)->from($edit)
            ->post($url, ['version' => 2])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, $templates->state('care_tips')['version']);

        // Uma chave fora do catalogo e um 404.
        $this->actingAs($admin)->post(route('admin.marketing.templates.layout.reset', 'nao_existe'), ['version' => 0])->assertNotFound();
    }

    public function test_restoring_a_revision_whose_layout_is_no_longer_valid_shows_one_readable_error(): void
    {
        $admin = $this->admin();
        $edit = route('admin.marketing.templates.edit', 'win_back');
        $templates = app(EmailTemplates::class);
        $code = PromoCode::factory()->create(['code' => 'VOLTA10', 'expires_at' => now()->addWeek()]);

        $layout = TemplateLayouts::clean('win_back', [
            ['type' => 'intro'],
            ['type' => 'coupon', 'code' => 'VOLTA10'],
        ]);
        $templates->saveLayered('win_back', [], 0, null, 'pt', $layout, true);
        $withCoupon = EmailTemplate::query()->where('key', 'win_back')->sole()->revisions()->sole();
        $templates->saveLayered('win_back', [], 1, null, 'pt', null, true);

        // O cupao ja nao serve.
        $code->update(['expires_at' => now()->subDay()]);

        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.restore', ['key' => 'win_back', 'revision' => $withCoupon->id]), ['version' => 2])
            ->assertRedirect($edit)
            ->assertSessionHasErrors('revision')
            ->assertSessionDoesntHaveErrors('layout.1.code');

        $this->assertStringStartsWith(
            'Esta versão tem um layout que já não é válido: ',
            (string) session('errors')->first('revision'),
        );
        $this->assertNull($templates->state('win_back')['layout']);
        $this->assertSame(2, $templates->state('win_back')['version']);
    }

    public function test_restoring_a_revision_whose_layout_lacks_a_required_block_shows_one_readable_error(): void
    {
        $admin = $this->admin();
        $edit = route('admin.marketing.templates.edit', 'abandoned_cart');
        $templates = app(EmailTemplates::class);

        $templates->saveLayered('abandoned_cart', [], 0, null, 'pt', TemplateLayouts::default('abandoned_cart'), true);
        // Uma revisao antiga (ou mexida a mao) sem o botao para retomar.
        $broken = EmailTemplate::query()->where('key', 'abandoned_cart')->sole()->revisions()->sole();
        $broken->update(['content' => ['layout' => [['type' => 'title'], ['type' => 'cart_items']]]]);
        $templates->saveLayered('abandoned_cart', [], 1, null, 'pt', null, true);

        $this->actingAs($admin)->from($edit)
            ->post(route('admin.marketing.templates.restore', ['key' => 'abandoned_cart', 'revision' => $broken->id]), ['version' => 2])
            ->assertRedirect($edit)
            ->assertSessionHasErrors('revision')
            ->assertSessionDoesntHaveErrors('layout');

        $this->assertSame(
            'Esta versão tem um layout que já não é válido: Falta o bloco obrigatório «Botão para retomar a compra».',
            (string) session('errors')->first('revision'),
        );
        $this->assertNull($templates->state('abandoned_cart')['layout']);
        $this->assertSame(2, $templates->state('abandoned_cart')['version']);
    }

    public function test_the_list_counts_a_layout_as_a_change_and_marks_it(): void
    {
        $admin = $this->admin();
        $templates = fn (): Collection => collect($this->actingAs($admin)->get(route('admin.marketing.templates.index'))->viewData('page')['props']['templates'])->keyBy('key');

        $this->assertFalse($templates()['care_tips']['changed']);
        $this->assertFalse($templates()['care_tips']['hasLayout']);

        // So o layout, em ingles: conta como alterado, com a lingua e a marca.
        app(EmailTemplates::class)->saveLayered('care_tips', [], 0, $admin, 'en', $this->careLayout(), true);

        $row = $templates()['care_tips'];
        $this->assertTrue($row['changed']);
        $this->assertTrue($row['hasLayout']);
        $this->assertSame(['en'], $row['languages']);
        $this->assertSame('Rita Admin', $row['changedBy']);
        $this->assertFalse($templates()['win_back']['hasLayout']);

        // So texto: alterado, sem a marca do layout.
        app(EmailTemplates::class)->saveLayered('win_back', ['intro' => 'Olá'], 0, $admin);
        $this->assertTrue($templates()['win_back']['changed']);
        $this->assertFalse($templates()['win_back']['hasLayout']);

        // Layout reposto: volta a ser o original.
        app(EmailTemplates::class)->resetLayout('care_tips', 1, $admin, 'en');
        $this->assertFalse($templates()['care_tips']['changed']);
        $this->assertFalse($templates()['care_tips']['hasLayout']);
    }
}
