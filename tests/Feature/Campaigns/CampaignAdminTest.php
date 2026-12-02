<?php

namespace Tests\Feature\Campaigns;

use App\Campaigns\CampaignAudience;
use App\Campaigns\CampaignScheduler;
use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignTarget;
use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Email\SendingRules;
use App\Email\Suppressions;
use App\Email\Tracking\ClickTracking;
use App\Http\Requests\Newsletter\SaveNewsletterRequest;
use App\Mail\NewsletterMail;
use App\Models\Category;
use App\Models\EmailLink;
use App\Models\EmailSuppression;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Newsletter\NewsletterSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

/**
 * O backoffice das campanhas: o tipo e o segmento gravam-se com o rascunho,
 * agendar e cancelar tem rotas proprias, e a frase "Vai para N pessoas..."
 * monta-se no servidor, sem nunca mostrar um email.
 */
class CampaignAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma quarta as 10:00 (Lisboa = UTC em dezembro).
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return [
            'subject' => 'Coisas novas',
            'preheader' => '',
            'sections' => [['type' => 'heading', 'text' => 'Olá']],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function campaign(string $type, array $attributes = []): Newsletter
    {
        return Newsletter::factory()->create(['type' => $type, ...$attributes]);
    }

    private function audience(): CampaignAudience
    {
        return app(CampaignAudience::class);
    }

    public function test_create_and_update_store_type_and_segment(): void
    {
        $category = Category::factory()->create();
        $this->actingAs($this->admin());

        $this->post(route('admin.newsletter.store'), $this->form([
            'type' => CampaignType::PROMO,
            'segment' => ['key' => CampaignSegment::CATEGORY, 'category_id' => (string) $category->id],
        ]))->assertRedirect();

        $campaign = Newsletter::query()->sole();
        $this->assertSame(CampaignType::PROMO, $campaign->type);
        $this->assertSame(['key' => CampaignSegment::CATEGORY, 'category_id' => $category->id], $campaign->segment);

        $this->put(route('admin.newsletter.update', $campaign), $this->form([
            'type' => CampaignType::CUSTOMERS,
            'segment' => ['key' => CampaignSegment::INACTIVE_90, 'category_id' => $category->id],
        ]))->assertRedirect();

        $campaign->refresh();
        $this->assertSame(CampaignType::CUSTOMERS, $campaign->type);
        // So fica o que a chave usa.
        $this->assertSame(['key' => CampaignSegment::INACTIVE_90], $campaign->segment);

        // Sem tipo nem segmento (o editor de antes): a newsletter, a todos.
        $this->post(route('admin.newsletter.store'), $this->form(['subject' => 'Sem tipo']))->assertRedirect();
        $plain = Newsletter::query()->where('subject', 'Sem tipo')->sole();
        $this->assertSame(CampaignType::NEWSLETTER, $plain->type);
        $this->assertSame(['key' => CampaignSegment::ALL], $plain->segment);

        // Gravar sem segmento mantem o gravado, se o tipo nao mudou.
        $this->put(route('admin.newsletter.update', $campaign), $this->form(['type' => CampaignType::CUSTOMERS]))->assertRedirect();
        $this->assertSame(['key' => CampaignSegment::INACTIVE_90], $campaign->fresh()->segment);

        // O que nao serve e recusado, com o caminho do campo, e nada muda.
        $this->put(route('admin.newsletter.update', $campaign), $this->form(['subject' => 'Mudado', 'type' => 'sms']))
            ->assertSessionHasErrors('type');
        $this->put(route('admin.newsletter.update', $campaign), $this->form([
            'subject' => 'Mudado',
            'type' => CampaignType::CUSTOMERS,
            'segment' => ['key' => CampaignSegment::NEVER_BOUGHT],
        ]))->assertSessionHasErrors('segment.key');
        $this->put(route('admin.newsletter.update', $campaign), $this->form([
            'subject' => 'Mudado',
            'type' => CampaignType::PROMO,
            'segment' => ['key' => CampaignSegment::CATEGORY, 'category_id' => 9999],
        ]))->assertSessionHasErrors('segment.category_id');
        // O aviso de servico nao leva produtos nem cupao.
        $this->put(route('admin.newsletter.update', $campaign), $this->form([
            'subject' => 'Mudado',
            'type' => CampaignType::SERVICE,
            'segment' => ['key' => CampaignSegment::OPEN_ORDERS],
            'sections' => [['type' => 'coupon', 'code' => 'X', 'text' => '']],
        ]))->assertSessionHasErrors('sections.0.type');

        $this->assertSame('Coisas novas', $campaign->fresh()->subject);
        $this->assertSame(CampaignType::CUSTOMERS, $campaign->fresh()->type);
    }

    public function test_schedule_route_schedules_and_shows_the_sentence(): void
    {
        NewsletterSubscription::factory()->count(2)->create();
        NewsletterSubscription::factory()->legacy()->create();
        $campaign = $this->campaign(CampaignType::PROMO);
        $this->actingAs($this->admin());
        // Os segundos de agora nao entram na hora agendada.
        CarbonImmutable::setTestNow('2026-12-02 10:00:37');

        $this->post(route('admin.newsletter.schedule', $campaign), ['scheduled_at' => '2026-12-12T10:00'])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('inertia.flash_data.toast.message', 'Agendada. Vai para 2 pessoas, sábado, 12 de dezembro, às 10h00; 1 salta (1 sem base).');

        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->status);
        $this->assertSame('2026-12-12 10:00:00', $campaign->scheduled_at?->format('Y-m-d H:i:s'));

        // A pagina mostra a hora de Lisboa e a mesma frase.
        $this->get(route('admin.newsletter.edit', $campaign))->assertInertia(fn (Assert $page) => $page
            ->where('campaign.status', Newsletter::STATUS_SCHEDULED)
            ->where('campaign.scheduledAt', '2026-12-12 10:00')
            ->where('audience.sentence', 'Vai para 2 pessoas, sábado, 12 de dezembro, às 10h00; 1 salta (1 sem base).'));

        // Fora das horas, mal escrito ou em falta: recusado, e fica como estava.
        foreach (['2026-12-12T20:00', '2026-12-12 10:00', '12/12/2026 10:00', ''] as $at) {
            $this->post(route('admin.newsletter.schedule', $campaign), ['scheduled_at' => $at])
                ->assertSessionHasErrors('scheduled_at');
        }
        $this->assertSame('2026-12-12 10:00:00', $campaign->fresh()->scheduled_at?->format('Y-m-d H:i:s'));

        // A hora escrita e a de Lisboa, tambem na hora de verao (UTC+1).
        CarbonImmutable::setTestNow('2026-06-01 10:00:00');
        $summer = $this->campaign(CampaignType::PROMO);
        $this->post(route('admin.newsletter.schedule', $summer), ['scheduled_at' => '2026-06-10T09:30'])
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-06-10 08:30:00', $summer->fresh()->scheduled_at?->format('Y-m-d H:i:s'));
        $this->post(route('admin.newsletter.schedule', $summer), ['scheduled_at' => '2026-06-10T08:30'])
            ->assertSessionHasErrors('scheduled_at');
    }

    public function test_saving_and_counting_resolve_type_and_segment_the_same_way(): void
    {
        $category = Category::factory()->create();
        $categorySegment = ['key' => CampaignSegment::CATEGORY, 'category_id' => $category->id];
        $saved = $this->campaign(CampaignType::PROMO, ['segment' => $categorySegment]);

        foreach ([
            // Nada: o gravado.
            [[], CampaignType::PROMO, $categorySegment],
            // O mesmo tipo, sem segmento: o segmento gravado.
            [['type' => CampaignType::PROMO], CampaignType::PROMO, $categorySegment],
            // Outro tipo, sem segmento: o primeiro do tipo novo.
            [['type' => CampaignType::CUSTOMERS], CampaignType::CUSTOMERS, ['key' => CampaignSegment::ALL]],
            // Um segmento nulo e o primeiro do tipo.
            [['segment' => null], CampaignType::PROMO, ['key' => CampaignSegment::ALL]],
            [['type' => null, 'segment' => ['key' => CampaignSegment::NEVER_BOUGHT]], CampaignType::PROMO, ['key' => CampaignSegment::NEVER_BOUGHT]],
        ] as [$input, $type, $segment]) {
            $this->assertSame(['type' => $type, 'segment' => $segment, 'locale' => null], CampaignTarget::resolve($saved, $input));
        }

        // Uma nova: a newsletter, a todos.
        $this->assertSame(
            ['type' => CampaignType::NEWSLETTER, 'segment' => ['key' => CampaignSegment::ALL], 'locale' => null],
            CampaignTarget::resolve(null, []),
        );

        foreach ([
            [['type' => 'sms'], 'type'],
            [['type' => [CampaignType::PROMO]], 'type'],
            [['segment' => CampaignSegment::ALL], 'segment.key'],
            [['type' => CampaignType::SERVICE, 'segment' => ['key' => CampaignSegment::ALL]], 'segment.key'],
        ] as [$input, $key]) {
            try {
                CampaignTarget::resolve($saved, $input);
                $this->fail("Esperava um erro em {$key}.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        // Os dois caminhos (gravar e contar) recusam o mesmo, no mesmo campo.
        $this->actingAs($this->admin());
        $this->put(route('admin.newsletter.update', $saved), $this->form(['type' => [CampaignType::PROMO]]))
            ->assertSessionHasErrors('type');
        $this->getJson(route('admin.newsletter.audience', [$saved, 'type' => [CampaignType::PROMO]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('type');
        $this->put(route('admin.newsletter.update', $saved), $this->form(['segment' => CampaignSegment::ALL]))
            ->assertSessionHasErrors('segment.key');
        $this->getJson(route('admin.newsletter.audience', [$saved, 'segment' => CampaignSegment::ALL]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('segment.key');
        $this->assertSame($categorySegment, $saved->fresh()->segment);
    }

    public function test_schedule_reports_a_bad_hour_before_asking_confirm_recent(): void
    {
        $this->campaign(CampaignType::NEWSLETTER, [
            'status' => Newsletter::STATUS_SENT,
            'started_at' => '2026-11-27 10:00:00',
            'finished_at' => '2026-11-27 11:00:00',
        ]);
        $newsletter = $this->campaign(CampaignType::NEWSLETTER);
        $this->actingAs($this->admin());

        $this->post(route('admin.newsletter.schedule', $newsletter), ['scheduled_at' => '2026-12-12T21:00'])
            ->assertSessionHasErrors(['scheduled_at' => 'Escolhe uma hora entre as 9h00 e as 19h59 (hora de Lisboa).'])
            ->assertSessionDoesntHaveErrors('confirm_recent');
        $this->post(route('admin.newsletter.schedule', $newsletter), ['scheduled_at' => '2026-12-02T10:05'])
            ->assertSessionHasErrors('scheduled_at')
            ->assertSessionDoesntHaveErrors('confirm_recent');
        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->fresh()->status);

        // Uma cancelada diz que foi cancelada, e nao que ja saiu.
        $cancelled = $this->campaign(CampaignType::PROMO, ['status' => Newsletter::STATUS_CANCELLED, 'cancelled_at' => '2026-12-01 10:00:00']);
        $this->post(route('admin.newsletter.schedule', $cancelled), ['scheduled_at' => '2026-12-12T10:00'])
            ->assertSessionHasErrors(['newsletter' => 'Esta campanha foi cancelada: já não se envia nem se agenda.']);
        $sent = $this->campaign(CampaignType::PROMO, ['status' => Newsletter::STATUS_SENT]);
        $this->post(route('admin.newsletter.schedule', $sent), ['scheduled_at' => '2026-12-12T10:00'])
            ->assertSessionHasErrors(['newsletter' => 'Esta campanha já saiu.']);
    }

    public function test_the_schedule_window_follows_the_sending_rules(): void
    {
        $newsletter = $this->campaign(CampaignType::PROMO);
        $this->actingAs($this->admin());
        app(SendingRules::class)->update(10, 18, 1);
        $message = 'Escolhe uma hora entre as 10h00 e as 17h59 (hora de Lisboa).';

        $this->post(route('admin.newsletter.schedule', $newsletter), ['scheduled_at' => '2026-12-12T09:30'])
            ->assertSessionHasErrors(['scheduled_at' => $message]);
        $this->post(route('admin.newsletter.schedule', $newsletter), ['scheduled_at' => '2026-12-12T18:00'])
            ->assertSessionHasErrors(['scheduled_at' => $message]);
        $this->post(route('admin.newsletter.schedule', $newsletter), ['scheduled_at' => '2026-12-12T09:59'])
            ->assertSessionHasErrors(['scheduled_at' => $message]);

        // Dentro da janela: passa a hora e so falha mais adiante (0 pessoas).
        foreach (['10:00', '17:30', '17:59'] as $time) {
            $this->post(route('admin.newsletter.schedule', $newsletter), ['scheduled_at' => "2026-12-12T{$time}"])
                ->assertSessionDoesntHaveErrors('scheduled_at')
                ->assertSessionHasErrors(['newsletter' => NewsletterSender::NO_RECIPIENTS]);
        }
    }

    public function test_a_cancelled_campaign_can_be_deleted_but_a_scheduled_one_cannot(): void
    {
        $cancelled = $this->campaign(CampaignType::PROMO, ['status' => Newsletter::STATUS_CANCELLED, 'cancelled_at' => '2026-12-01 10:00:00']);
        $scheduled = $this->campaign(CampaignType::PROMO, ['status' => Newsletter::STATUS_SCHEDULED, 'scheduled_at' => '2026-12-12 10:00:00']);
        $this->actingAs($this->admin());

        $this->delete(route('admin.newsletter.destroy', $cancelled))->assertRedirect(route('admin.newsletter.index'));
        $this->assertModelMissing($cancelled);

        // A agendada cancela-se primeiro; so depois se apaga.
        $this->delete(route('admin.newsletter.destroy', $scheduled))->assertForbidden();
        $this->assertModelExists($scheduled);
    }

    public function test_schedule_asks_for_confirm_recent_only_for_the_newsletter_type(): void
    {
        NewsletterSubscription::factory()->create();
        $this->campaign(CampaignType::NEWSLETTER, [
            'status' => Newsletter::STATUS_SENT,
            'started_at' => '2026-11-27 10:00:00',
            'finished_at' => '2026-11-27 11:00:00',
        ]);
        $newsletter = $this->campaign(CampaignType::NEWSLETTER);
        $promo = $this->campaign(CampaignType::PROMO);
        $this->actingAs($this->admin());

        $this->post(route('admin.newsletter.schedule', $newsletter), ['scheduled_at' => '2026-12-12T10:00'])
            ->assertSessionHasErrors(['confirm_recent' => 'A caixa promete 1 email por mês; a última saiu há 5 dias.']);
        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->fresh()->status);

        $this->post(route('admin.newsletter.schedule', $newsletter), ['scheduled_at' => '2026-12-12T10:00', 'confirm_recent' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $newsletter->fresh()->status);

        $this->post(route('admin.newsletter.schedule', $promo), ['scheduled_at' => '2026-12-12T10:00'])
            ->assertSessionHasNoErrors();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $promo->fresh()->status);
    }

    public function test_cancel_route_cancels_a_scheduled_campaign(): void
    {
        $scheduled = $this->campaign(CampaignType::LAUNCH, [
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-12 10:00:00',
        ]);
        $draft = $this->campaign(CampaignType::LAUNCH);
        $this->actingAs($this->admin());

        $this->post(route('admin.newsletter.cancel', $scheduled))
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $scheduled->refresh();
        $this->assertSame(Newsletter::STATUS_CANCELLED, $scheduled->status);
        $this->assertNotNull($scheduled->cancelled_at);

        $this->post(route('admin.newsletter.cancel', $draft))->assertSessionHasErrors('newsletter');
        $this->assertSame(Newsletter::STATUS_DRAFT, $draft->fresh()->status);

        // So um admin.
        $this->actingAs(User::factory()->production()->create())
            ->post(route('admin.newsletter.cancel', $draft))
            ->assertForbidden();
    }

    public function test_staff_without_the_campaign_permission_can_neither_schedule_nor_cancel(): void
    {
        NewsletterSubscription::factory()->create();
        $draft = $this->campaign(CampaignType::PROMO);
        $scheduled = $this->campaign(CampaignType::PROMO, [
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-12 10:00:00',
        ]);
        $production = User::factory()->production()->create();

        // A mesma porta das outras rotas das campanhas (so um admin).
        $this->actingAs($production)->get(route('admin.newsletter.edit', $draft))->assertForbidden();
        $this->actingAs($production)
            ->post(route('admin.newsletter.schedule', $draft), ['scheduled_at' => '2026-12-12T10:00'])
            ->assertForbidden();
        $this->actingAs($production)->post(route('admin.newsletter.cancel', $scheduled))->assertForbidden();

        $this->assertSame(Newsletter::STATUS_DRAFT, $draft->fresh()->status);
        $this->assertNull($draft->fresh()->scheduled_at);
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $scheduled->fresh()->status);
        $this->assertNull($scheduled->fresh()->cancelled_at);
    }

    public function test_the_audience_endpoint_writes_nothing(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        NewsletterSubscription::factory()->legacy()->create(['email' => 'rui@exemplo.pt']);
        $category = Category::factory()->create();
        $campaign = $this->campaign(CampaignType::NEWSLETTER, [
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-12 10:00:00',
        ]);
        $newsletters = Newsletter::query()->orderBy('id')->get()->map->getAttributes()->all();
        $subscriptions = NewsletterSubscription::query()->orderBy('id')->get()->map->getAttributes()->all();
        $this->actingAs($this->admin());

        // Outro tipo e outro segmento no pedido: so se contam.
        foreach ([
            [],
            ['type' => CampaignType::PROMO],
            ['type' => CampaignType::PROMO, 'segment' => ['key' => CampaignSegment::CATEGORY, 'category_id' => $category->id]],
            ['type' => CampaignType::SERVICE, 'segment' => ['key' => CampaignSegment::OPEN_ORDERS]],
        ] as $query) {
            $this->getJson(route('admin.newsletter.audience', [$campaign, ...$query]))->assertOk();
        }

        $this->assertSame($newsletters, Newsletter::query()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($subscriptions, NewsletterSubscription::query()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertDatabaseCount('newsletters', 1);
        $this->assertDatabaseCount('outbound_emails', 0);
    }

    public function test_sending_or_scheduling_a_campaign_nobody_would_receive_is_refused(): void
    {
        // So uma inscricao v1: a promocao nao chega a ninguem.
        NewsletterSubscription::factory()->legacy()->create();
        $campaign = $this->campaign(CampaignType::PROMO);
        $this->actingAs($this->admin());

        $this->post(route('admin.newsletter.schedule', $campaign), ['scheduled_at' => '2026-12-12T10:00'])
            ->assertSessionHasErrors(['newsletter' => NewsletterSender::NO_RECIPIENTS]);
        $this->post(route('admin.newsletter.send', $campaign))
            ->assertSessionHasErrors(['newsletter' => NewsletterSender::NO_RECIPIENTS]);

        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->status);
        $this->assertNull($campaign->scheduled_at);
        $this->assertNull($campaign->started_at);
        $this->assertDatabaseCount('outbound_emails', 0);

        // O arranque sozinho recusa da mesma maneira: volta a rascunho, com um aviso.
        $campaign->forceFill(['status' => Newsletter::STATUS_SCHEDULED, 'scheduled_at' => '2026-12-02 09:59:00'])->save();
        Exceptions::fake();
        $this->assertNull(app(CampaignScheduler::class)->startDue(CarbonImmutable::now()));
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->fresh()->status);
        $this->assertDatabaseCount('outbound_emails', 0);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), "#{$campaign->id}"));
    }

    public function test_saving_a_scheduled_campaign_returns_it_to_draft(): void
    {
        $campaign = $this->campaign(CampaignType::PROMO, [
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-12 10:00:00',
        ]);
        $this->actingAs($this->admin());

        $this->put(route('admin.newsletter.update', $campaign), $this->form(['subject' => 'Mudei', 'type' => CampaignType::PROMO]))
            ->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.message', 'Rascunho guardado. Deixou de estar agendada: agenda outra vez quando estiver pronta.');

        $campaign->refresh();
        $this->assertSame('Mudei', $campaign->subject);
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->status);
        $this->assertNull($campaign->scheduled_at);
    }

    public function test_saving_a_scheduled_campaign_unchanged_keeps_it_scheduled(): void
    {
        // A pre-visualizacao e o teste gravam antes: sem nada mudado, o que se
        // agendou continua a ser o que la esta.
        $campaign = $this->campaign(CampaignType::PROMO, [
            'subject' => 'Igual',
            'sections' => [['type' => 'heading', 'text' => 'Olá']],
            'segment' => ['key' => CampaignSegment::ALL],
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-12 10:00:00',
        ]);

        $this->actingAs($this->admin())
            ->put(route('admin.newsletter.update', $campaign), $this->form([
                'subject' => 'Igual',
                'type' => CampaignType::PROMO,
                'segment' => ['key' => CampaignSegment::ALL, 'category_id' => null],
            ]))
            ->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.message', 'Rascunho guardado.');

        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->status);
        $this->assertSame('2026-12-12 10:00:00', $campaign->scheduled_at?->format('Y-m-d H:i:s'));
    }

    public function test_a_campaign_claimed_between_page_load_and_save_is_not_written(): void
    {
        $campaign = $this->campaign(CampaignType::PROMO, [
            'subject' => 'Original',
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-02 10:00:00',
        ]);

        // O pedido passa o `authorize` com a campanha ainda agendada; o
        // agendador arranca-a logo a seguir, antes de o controlador gravar.
        $this->app->afterResolving(SaveNewsletterRequest::class, function () use ($campaign): void {
            Newsletter::query()->whereKey($campaign->id)->update(['status' => Newsletter::STATUS_SENDING]);
        });

        $this->actingAs($this->admin())
            ->put(route('admin.newsletter.update', $campaign), $this->form(['subject' => 'Mudei', 'type' => CampaignType::PROMO]))
            ->assertForbidden();

        $campaign->refresh();
        $this->assertSame('Original', $campaign->subject);
        $this->assertSame(Newsletter::STATUS_SENDING, $campaign->status);
        $this->assertSame('2026-12-02 10:00:00', $campaign->scheduled_at?->format('Y-m-d H:i:s'));
    }

    public function test_audience_endpoint_returns_counts_without_emails(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        NewsletterSubscription::factory()->legacy()->create(['email' => 'rui@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'queixou@exemplo.pt']);
        app(Suppressions::class)->suppress('queixou@exemplo.pt', EmailSuppression::REASON_COMPLAINT);
        $category = Category::factory()->create();
        $campaign = $this->campaign(CampaignType::NEWSLETTER);
        $this->actingAs($this->admin());

        // O que esta gravado: a newsletter chega aos tres temas.
        $response = $this->getJson(route('admin.newsletter.audience', $campaign))
            ->assertOk()
            ->assertExactJson([
                'recipients' => 2,
                'skipped' => ['suppressed' => 1, 'no_base' => 0],
                'sentence' => 'Vai para 2 pessoas agora; 1 salta (1 suprimida).',
            ]);
        $this->assertStringNotContainsString('@', (string) $response->getContent());

        // O tipo e o segmento do pedido, antes de gravar: a promocao nao chega a
        // quem so aceitou o mensal.
        $this->getJson(route('admin.newsletter.audience', [$campaign, 'type' => CampaignType::PROMO]))
            ->assertOk()
            ->assertJson([
                'recipients' => 1,
                'skipped' => ['suppressed' => 1, 'no_base' => 1],
                'sentence' => 'Vai para 1 pessoa agora; 2 saltam (1 sem base, 1 suprimida).',
            ]);
        $this->getJson(route('admin.newsletter.audience', [
            $campaign,
            'type' => CampaignType::PROMO,
            'segment' => ['key' => CampaignSegment::CATEGORY, 'category_id' => $category->id],
        ]))->assertOk()->assertJson(['recipients' => 0, 'sentence' => 'Vai para 0 pessoas agora.']);

        // O que nao serve da 422, com o campo.
        $this->getJson(route('admin.newsletter.audience', [$campaign, 'type' => 'sms']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('type');
        $this->getJson(route('admin.newsletter.audience', [
            $campaign,
            'type' => CampaignType::PROMO,
            'segment' => ['key' => CampaignSegment::OPEN_ORDERS],
        ]))->assertUnprocessable()->assertJsonValidationErrors('segment.key');

        // Gravada como agendada: a frase diz quando.
        $campaign->update(['status' => Newsletter::STATUS_SCHEDULED, 'scheduled_at' => '2026-12-12 10:00:00']);
        $this->getJson(route('admin.newsletter.audience', $campaign))
            ->assertJson(['sentence' => 'Vai para 2 pessoas, sábado, 12 de dezembro, às 10h00; 1 salta (1 suprimida).']);

        // So um admin.
        $this->actingAs(User::factory()->production()->create())
            ->getJson(route('admin.newsletter.audience', $campaign))
            ->assertForbidden();
    }

    public function test_sentence_wording(): void
    {
        $saturday = CarbonImmutable::parse('2026-12-12 10:00:00');
        $estimate = fn (int $recipients, int $noBase = 0, int $suppressed = 0): array => [
            'recipients' => $recipients,
            'skipped' => ['suppressed' => $suppressed, 'no_base' => $noBase],
        ];

        $this->assertSame(
            'Vai para 312 pessoas, sábado, 12 de dezembro, às 10h00; 14 saltam (8 sem base, 6 suprimidas).',
            $this->audience()->sentence($estimate(312, 8, 6), $saturday),
        );
        $this->assertSame(
            'Vai para 312 pessoas agora; 14 saltam (8 sem base, 6 suprimidas).',
            $this->audience()->sentence($estimate(312, 8, 6), null),
        );
        $this->assertSame('Vai para 312 pessoas agora.', $this->audience()->sentence($estimate(312), null));
        $this->assertSame(
            'Vai para 1 pessoa agora; 1 salta (1 suprimida).',
            $this->audience()->sentence($estimate(1, 0, 1), null),
        );
        $this->assertSame(
            'Vai para 1 pessoa agora; 2 saltam (1 sem base, 1 suprimida).',
            $this->audience()->sentence($estimate(1, 1, 1), null),
        );
        $this->assertSame('Vai para 0 pessoas agora; 3 saltam (3 sem base).', $this->audience()->sentence($estimate(0, 3), null));

        // A hora e o dia sao os de Lisboa (UTC+1 no verao), em portugues.
        $this->assertSame(
            'Vai para 2 pessoas, segunda-feira, 1 de junho, às 09h05.',
            $this->audience()->sentence($estimate(2), CarbonImmutable::parse('2026-06-01 08:05:00', 'UTC')),
        );
    }

    public function test_admin_test_send_respects_the_type(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $shop = rtrim((string) config('app.url'), '/').'/';
        $service = $this->campaign(CampaignType::SERVICE, [
            'subject' => 'Atraso',
            'segment' => ['key' => CampaignSegment::OPEN_ORDERS],
        ]);
        $customers = $this->campaign(CampaignType::CUSTOMERS, ['subject' => 'Clientes']);

        $this->actingAs($admin)->post(route('admin.newsletter.test', $service))->assertRedirect();
        $this->actingAs($admin)->post(route('admin.newsletter.test', $customers))->assertRedirect();

        Mail::assertSent(NewsletterMail::class, 2);
        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->subject === '[Teste] Atraso'
            && $mail->hasTo($admin->email)
            && $mail->family === EmailFamily::TRANSACTIONAL
            && $mail->kind === 'campaign_service'
            && $mail->unsubscribeUrl === null
            && $mail->preferencesUrl === null
            && ! isset($mail->headers()->text['List-Unsubscribe']));
        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->subject === '[Teste] Clientes'
            && $mail->family === EmailFamily::CUSTOMER
            && $mail->kind === 'campaign_customers'
            && $mail->unsubscribeUrl === $shop
            && $mail->preferencesUrl === null);
    }

    public function test_the_edit_page_tells_the_sending_hours(): void
    {
        $campaign = $this->campaign(CampaignType::PROMO);
        $this->actingAs($this->admin());

        $this->get(route('admin.newsletter.edit', $campaign))->assertInertia(fn (Assert $page) => $page
            ->where('campaign.sendingHours.opens', 9)
            ->where('campaign.sendingHours.closes', 20));

        app(SendingRules::class)->update(10, 18, 1);

        $this->get(route('admin.newsletter.edit', $campaign))->assertInertia(fn (Assert $page) => $page
            ->where('campaign.sendingHours.opens', 10)
            ->where('campaign.sendingHours.closes', 18));
    }

    public function test_the_edit_page_carries_types_categories_and_the_audience(): void
    {
        NewsletterSubscription::factory()->count(3)->create();
        $visible = Category::factory()->create(['name' => 'Vasos']);
        $hidden = Category::factory()->hidden()->create(['name' => 'Escondida']);
        Category::factory()->archived()->create(['name' => 'Arquivada']);
        $campaign = $this->campaign(CampaignType::PROMO, ['segment' => ['key' => CampaignSegment::ALL]]);

        $this->actingAs($this->admin())
            ->get(route('admin.newsletter.edit', $campaign))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/newsletter/edit', false)
                ->where('campaign.id', $campaign->id)
                ->where('campaign.type', CampaignType::PROMO)
                ->where('campaign.segment', ['key' => CampaignSegment::ALL])
                ->where('campaign.scheduledAt', null)
                ->where('campaign.cancelledAt', null)
                ->has('types', count(CampaignType::ALL))
                ->where('types.4', [
                    'value' => CampaignType::SERVICE,
                    'label' => 'Aviso de serviço',
                    'segments' => [CampaignSegment::OPEN_ORDERS],
                    'blocks' => CampaignType::blocks(CampaignType::SERVICE),
                ])
                // As arquivadas nao se escolhem.
                ->has('categories', 2)
                ->where('categories', fn (Collection $categories): bool => $categories->pluck('id')->sort()->values()->all() === [$visible->id, $hidden->id])
                ->where('audience.recipients', 3)
                ->where('audience.sentence', 'Vai para 3 pessoas agora.'));

        // Um segmento que deixou de servir nao parte a pagina: diz porque.
        $campaign->update(['segment' => ['key' => CampaignSegment::CATEGORY, 'category_id' => 9999]]);
        $this->get(route('admin.newsletter.edit', $campaign))->assertInertia(fn (Assert $page) => $page
            ->where('audience', null)
            ->where('audienceError', CampaignSegment::UNKNOWN_CATEGORY));
    }

    public function test_the_list_shows_the_type_and_the_scheduled_date(): void
    {
        $this->campaign(CampaignType::PROMO, ['status' => Newsletter::STATUS_SCHEDULED, 'scheduled_at' => '2026-12-12 10:00:00']);
        Newsletter::factory()->create();

        $this->actingAs($this->admin())
            ->get(route('admin.newsletter.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('newsletters.0.type', CampaignType::NEWSLETTER)
                ->where('newsletters.0.scheduledAt', null)
                ->where('newsletters.1.type', CampaignType::PROMO)
                ->where('newsletters.1.scheduledAt', '2026-12-12 10:00'));
    }

    public function test_sent_campaigns_show_clicks_and_sales_and_the_others_do_not(): void
    {
        $sent = Newsletter::factory()->create(['status' => Newsletter::STATUS_SENT, 'finished_at' => now()]);
        $draft = Newsletter::factory()->create(['status' => Newsletter::STATUS_DRAFT]);
        $outbound = OutboundEmail::factory()->create([
            'email' => 'ana@exemplo.pt',
            'family' => EmailFamily::MARKETING,
            'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'source_id' => $sent->id,
            'status' => OutboundEmail::STATUS_SENT,
        ]);
        EmailLink::factory()->create(['outbound_email_id' => $outbound->id, 'clicks' => 4]);
        Order::factory()->paid()->channel('website')->create(['total_cents' => 3500])
            ->forceFill(['attribution_source_type' => OutboundEmail::SOURCE_NEWSLETTER, 'attribution_source_id' => $sent->id])
            ->save();

        $expected = ['clickers' => 1, 'clicks' => 4, 'orders' => 1, 'revenue_cents' => 3500];

        // Com a medicao desligada a pagina diz-o, e leva os numeros que houver.
        $response = $this->actingAs($this->admin())->get(route('admin.newsletter.index'));
        $response->assertInertia(fn (Assert $page) => $page
            ->where('clickTracking', false)
            ->where('newsletters.0.id', $draft->id)
            ->where('newsletters.0.stats', null)
            ->where('newsletters.1.id', $sent->id)
            ->where('newsletters.1.stats', $expected));
        $this->assertStringNotContainsString('@exemplo.pt', (string) $response->getContent());

        app(ClickTracking::class)->enable();

        $this->get(route('admin.newsletter.index'))->assertInertia(fn (Assert $page) => $page->where('clickTracking', true));
        $this->get(route('admin.newsletter.edit', $sent))->assertInertia(fn (Assert $page) => $page
            ->where('stats', $expected)
            ->where('clickTracking', true));
        $this->get(route('admin.newsletter.edit', $draft))->assertInertia(fn (Assert $page) => $page->where('stats', null));
    }
}
