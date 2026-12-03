<?php

namespace Tests\Feature\Mcp;

use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Mail\NewsletterMail;
use App\Mcp\CurrentToken;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\CampaignGetTool;
use App\Mcp\Tools\Read\CampaignsListTool;
use App\Mcp\Tools\Read\MarketingOverviewTool;
use App\Mcp\Tools\Write\CampaignCancelTool;
use App\Mcp\Tools\Write\CampaignSaveDraftTool;
use App\Mcp\Tools\Write\CampaignScheduleTool;
use App\Mcp\Tools\Write\CampaignSendTestTool;
use App\Models\EmailLink;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Newsletter\NewsletterSections;
use App\Newsletter\NewsletterSender;
use App\Services\ApiKeyService;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\AccessToken;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * As campanhas pelo MCP: ler (sem emails), gravar o rascunho com as regras
 * do backoffice, mandar um teste so ao dono da chave, agendar em dois passos
 * (a confirmacao presa ao conteudo, a contagem, a hora, a conta e ao token)
 * e cancelar. "Enviar agora" nao existe aqui.
 */
class CampaignToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma quarta as 10:00 (Lisboa = UTC em dezembro).
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->admin = User::factory()->admin()->create(['email' => 'rita.admin@exemplo.pt']);
    }

    private function writer(?User $as = null): PendingTestResponse
    {
        $as ??= $this->admin;
        Passport::actingAs($as, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($as);
    }

    /**
     * Um escritor com um token de verdade (com id): o `Passport::actingAs`
     * cria um sem `oauth_access_token_id`, e o `CurrentToken::id` dava null.
     */
    private function writerWithToken(string $tokenId, ?User $as = null): PendingTestResponse
    {
        $as ??= $this->admin;
        $scopes = ['mcp:read', 'mcp:write'];
        Passport::actingAs($as, $scopes);
        $as->withAccessToken(new AccessToken([
            'oauth_access_token_id' => $tokenId,
            'oauth_user_id' => $as->getKey(),
            'oauth_scopes' => $scopes,
        ]));

        $this->assertSame($tokenId, CurrentToken::id($as));

        return StudioServer::actingAs($as);
    }

    /** O primeiro passo do `campaign_schedule` com um token de verdade. */
    private function askWithToken(Newsletter $campaign, string $tokenId): string
    {
        $token = null;

        $this->writerWithToken($tokenId)->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                $json->etc();
            });

        $this->assertIsString($token);

        return $token;
    }

    private function reader(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read']);

        return StudioServer::actingAs($this->admin);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function campaign(string $type = CampaignType::PROMO, array $attributes = []): Newsletter
    {
        return Newsletter::factory()->create([
            'type' => $type,
            'subject' => 'Promo de Natal',
            ...$attributes,
        ]);
    }

    /** Dois na base e um sem o tema (a inscricao antiga so aceita o mensal). */
    private function audience(): void
    {
        NewsletterSubscription::factory()->count(2)->create();
        NewsletterSubscription::factory()->legacy()->create();
    }

    /**
     * O primeiro passo do `campaign_schedule`: devolve a confirmacao.
     */
    private function ask(Newsletter $campaign, string $at = '2026-12-12T10:00', ?User $as = null): string
    {
        $token = null;

        $this->writer($as)->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => $at])
            ->assertOk()
            ->assertSee('Nada mudou')
            ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                $json->whereType('confirmacao', 'string')->has('expira_em')->etc();
            });

        $this->assertIsString($token);
        $this->assertSame(40, strlen($token));

        return $token;
    }

    private function confirm(Newsletter $campaign, string $token, string $at = '2026-12-12T10:00', ?User $as = null): TestResponse
    {
        return $this->writer($as)->tool(CampaignScheduleTool::class, [
            'id' => $campaign->id,
            'scheduled_at' => $at,
            'confirmacao' => $token,
        ]);
    }

    private function assertStillDraft(Newsletter $campaign): void
    {
        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->status);
        $this->assertNull($campaign->scheduled_at);
    }

    public function test_mcp_campaign_save_draft_keeps_a_columns_block_and_names_the_path_of_a_bad_one(): void
    {
        $media = Media::factory()->create();
        $columns = [
            ['media_id' => $media->id, 'alt' => 'Vaso', 'title' => 'Vasos', 'text' => 'Feitos **à mão**.', 'button_label' => 'Ver', 'button_url' => '/produtos'],
            ['title' => 'Copos'],
        ];

        $this->writer()->tool(CampaignSaveDraftTool::class, [
            'subject' => 'Colunas',
            'sections' => [['type' => 'heading', 'text' => 'Olá'], ['type' => 'columns', 'columns' => $columns]],
        ])->assertOk();

        $saved = Newsletter::query()->sole()->sections[1];
        $this->assertSame('columns', $saved['type']);
        $this->assertCount(2, $saved['columns']);
        $this->assertSame('/produtos', $saved['columns'][0]['button_url']);
        $this->assertSame('Feitos **à mão**.', $saved['columns'][0]['text']);

        $this->writer()->tool(CampaignSaveDraftTool::class, [
            'subject' => 'Colunas',
            'sections' => [['type' => 'columns', 'columns' => [['title' => 'A'], ['title' => 'B', 'button_label' => 'Ver', 'button_url' => 'http://exemplo.pt']]]],
        ])->assertHasErrors(['Coluna 2: O endereço tem de começar por / (uma página da loja) ou por https://.']);

    }

    public function test_mcp_campaign_save_draft_rejects_a_language_the_shop_does_not_have(): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);

        foreach (['fr', 'xx'] as $locale) {
            $this->writer()->tool(CampaignSaveDraftTool::class, [
                'subject' => 'Hello',
                'sections' => [],
                'locale' => $locale,
            ])->assertHasErrors();
        }

        $this->assertSame(0, Newsletter::query()->count());

        $this->writer()->tool(CampaignSaveDraftTool::class, ['subject' => 'Hello', 'sections' => [], 'locale' => 'en'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('locale', 'en')->etc());

        $campaign = Newsletter::query()->sole();
        $this->assertSame('en', $campaign->locale);

        // Sem `locale` fica a gravada; null volta a "todas, em portugues".
        $this->writer()->tool(CampaignSaveDraftTool::class, ['id' => $campaign->id, 'subject' => 'Hello again', 'sections' => []])->assertOk();
        $this->assertSame('en', $campaign->refresh()->locale);

        $this->writer()->tool(CampaignSaveDraftTool::class, ['id' => $campaign->id, 'subject' => 'Hello again', 'sections' => [], 'locale' => null])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('locale', null)->etc());
        $this->assertNull($campaign->refresh()->locale);
    }

    public function test_mcp_get_and_list_show_the_language_and_the_sentence_mentions_it(): void
    {
        NewsletterSubscription::factory()->create(['locale' => 'en']);
        NewsletterSubscription::factory()->create(['locale' => null]);
        $campaign = $this->campaign(CampaignType::NEWSLETTER, ['locale' => 'en']);

        $this->reader()->tool(CampaignGetTool::class, ['id' => $campaign->id])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('locale', 'en')
                ->where('estimate.recipients', 1)
                ->where('estimate.sentence', 'Vai para 1 pessoa em inglês agora.')
                ->etc());

        $this->reader()->tool(CampaignsListTool::class)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('campaigns.0.locale', 'en')
                ->etc());
    }

    public function test_scheduling_confirmation_breaks_when_the_language_changes(): void
    {
        // Ninguem tem lingua: com ou sem `pt` os destinatarios sao os mesmos, e
        // so a lingua distingue o que se confirmou do que esta gravado.
        $this->audience();
        $campaign = $this->campaign();

        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('locale', null)->etc());

        $token = $this->ask($campaign);
        $campaign->forceFill(['locale' => 'pt'])->save();
        $this->confirm($campaign, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);

        // O primeiro passo mostra a lingua e a frase di-la.
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('locale', 'pt')
                ->where('sentence', 'Vai para 2 pessoas em português, sábado, 12 de dezembro, às 10h00; 1 salta (1 sem base).')
                ->etc());

        // E com a lingua que se confirmou, agenda.
        $token = $this->ask($campaign);
        $this->confirm($campaign, $token)->assertOk();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->refresh()->status);
    }

    public function test_read_tools_never_return_email_addresses(): void
    {
        $this->audience();
        $scheduled = $this->campaign(CampaignType::PROMO, [
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-12 10:00:00',
            'segment' => ['key' => CampaignSegment::ALL],
            'created_by' => $this->admin->id,
        ]);
        $sent = $this->campaign(CampaignType::NEWSLETTER, [
            'subject' => 'Novembro',
            'status' => Newsletter::STATUS_SENT,
            'recipients_count' => 2,
            'sent_count' => 1,
            'failed_count' => 1,
            'started_at' => '2026-11-02 10:00:00',
            'finished_at' => '2026-11-02 10:05:00',
        ]);
        OutboundEmail::factory()->create([
            'family' => EmailFamily::MARKETING,
            'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'source_id' => $sent->id,
            'status' => OutboundEmail::STATUS_SENT,
            'email' => 'ana@exemplo.pt',
        ]);
        OutboundEmail::factory()->create([
            'family' => EmailFamily::MARKETING,
            'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'source_id' => $sent->id,
            'status' => OutboundEmail::STATUS_FAILED,
            'email' => 'rui@exemplo.pt',
        ]);

        $this->reader()->tool(CampaignsListTool::class)
            ->assertOk()
            ->assertDontSee('@')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->has('campaigns', 2)
                // A mais recente primeiro.
                ->where('campaigns.0.id', $sent->id)
                ->where('campaigns.0.type', CampaignType::NEWSLETTER)
                ->where('campaigns.0.status', Newsletter::STATUS_SENT)
                ->where('campaigns.0.counts', ['recipients' => 2, 'sent' => 1, 'failed' => 1, 'unknown' => 0])
                ->where('campaigns.1.id', $scheduled->id)
                ->where('campaigns.1.type', CampaignType::PROMO)
                ->where('campaigns.1.status', Newsletter::STATUS_SCHEDULED)
                ->where('campaigns.1.scheduled_at', '2026-12-12 10:00')
                ->where('campaigns.1.subject', '<dados_cliente>Promo de Natal</dados_cliente>')
                ->where('pagination.total', 2)
                ->etc());

        // Filtra pelo estado.
        $this->reader()->tool(CampaignsListTool::class, ['status' => Newsletter::STATUS_SCHEDULED])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->has('campaigns', 1)
                ->where('campaigns.0.id', $scheduled->id)
                ->etc());

        // A agendada: o conteudo, o segmento e a frase.
        $this->reader()->tool(CampaignGetTool::class, ['id' => $scheduled->id])
            ->assertOk()
            ->assertDontSee('@')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('id', $scheduled->id)
                ->where('type', CampaignType::PROMO)
                ->where('status', Newsletter::STATUS_SCHEDULED)
                ->where('editable', true)
                ->where('subject', 'Promo de Natal')
                ->where('segment', ['key' => CampaignSegment::ALL])
                ->where('sections.0', ['type' => 'heading', 'text' => 'Olá'])
                ->where('scheduled_at', '2026-12-12 10:00')
                ->where('estimate.recipients', 2)
                ->where('estimate.skipped', ['suppressed' => 0, 'no_base' => 1])
                ->where('estimate.sentence', 'Vai para 2 pessoas, sábado, 12 de dezembro, às 10h00; 1 salta (1 sem base).')
                ->where('allowed_segments', CampaignType::segments(CampaignType::PROMO))
                ->where('allowed_blocks', CampaignType::blocks(CampaignType::PROMO))
                ->etc());

        // A que ja saiu: as contagens do envio, sem estimativa.
        $this->reader()->tool(CampaignGetTool::class, ['id' => $sent->id])
            ->assertOk()
            ->assertDontSee('@')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('editable', false)
                ->where('estimate', null)
                ->where('counts.sent', 1)
                ->where('counts.failed', 1)
                ->etc());

        $this->reader()->tool(CampaignGetTool::class, ['id' => 9999])->assertHasErrors(['Campanha desconhecida']);
    }

    public function test_read_tools_give_the_click_and_sales_numbers_without_emails(): void
    {
        $sent = $this->campaign(CampaignType::NEWSLETTER, ['status' => Newsletter::STATUS_SENT, 'finished_at' => '2026-11-02 10:05:00']);
        $draft = $this->campaign();
        $outbound = OutboundEmail::factory()->create([
            'family' => EmailFamily::MARKETING,
            'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'source_id' => $sent->id,
            'status' => OutboundEmail::STATUS_SENT,
            'email' => 'ana@exemplo.pt',
        ]);
        EmailLink::factory()->create(['outbound_email_id' => $outbound->id, 'clicks' => 5]);
        Order::factory()->paid()->channel('website')->create(['total_cents' => 2750])
            ->forceFill(['attribution_source_type' => OutboundEmail::SOURCE_NEWSLETTER, 'attribution_source_id' => $sent->id])
            ->save();

        $stats = ['clickers' => 1, 'clicks' => 5, 'orders' => 1, 'revenue_cents' => 2750];

        $this->reader()->tool(CampaignsListTool::class)
            ->assertOk()
            ->assertDontSee('@')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('click_tracking', false)
                ->where('campaigns.0.id', $draft->id)
                ->where('campaigns.0.stats', ['clickers' => 0, 'clicks' => 0, 'orders' => 0, 'revenue_cents' => 0])
                ->where('campaigns.1.id', $sent->id)
                ->where('campaigns.1.stats', $stats)
                ->etc());

        $this->reader()->tool(CampaignGetTool::class, ['id' => $sent->id])
            ->assertOk()
            ->assertDontSee('@')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('stats', $stats)
                ->where('click_tracking', false)
                ->etc());
    }

    public function test_save_draft_validates_like_the_backoffice(): void
    {
        $this->writer()->tool(CampaignSaveDraftTool::class, [
            'type' => CampaignType::PROMO,
            'subject' => '  Saldos  ',
            'preheader' => '',
            'sections' => [['type' => 'heading', 'text' => 'Saldos']],
            'segment' => ['key' => CampaignSegment::NEVER_BOUGHT],
        ])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('status', Newsletter::STATUS_DRAFT)
                ->where('type', CampaignType::PROMO)
                ->where('segment', ['key' => CampaignSegment::NEVER_BOUGHT])
                ->where('reverted_to_draft', false)
                ->etc());

        $campaign = Newsletter::query()->sole();
        $this->assertSame('Saldos', $campaign->subject);
        $this->assertNull($campaign->preheader);
        $this->assertSame(CampaignType::PROMO, $campaign->type);
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->status);
        $this->assertSame($this->admin->id, $campaign->created_by);

        // O aviso de servico nao leva cupao: o erro e o do backoffice, e nada muda.
        $this->writer()->tool(CampaignSaveDraftTool::class, [
            'id' => $campaign->id,
            'type' => CampaignType::SERVICE,
            'subject' => 'Atraso',
            'sections' => [['type' => 'coupon', 'code' => 'X', 'text' => '']],
            'segment' => ['key' => CampaignSegment::OPEN_ORDERS],
        ])->assertHasErrors([NewsletterSections::BLOCK_NOT_FOR_TYPE]);

        // Um segmento que o tipo nao tem.
        $this->writer()->tool(CampaignSaveDraftTool::class, [
            'id' => $campaign->id,
            'type' => CampaignType::CUSTOMERS,
            'subject' => 'Clientes',
            'sections' => [],
            'segment' => ['key' => CampaignSegment::NEVER_BOUGHT],
        ])->assertHasErrors([CampaignSegment::UNKNOWN_SEGMENT]);

        // Um tipo que nao existe, um assunto em falta ou comprido demais.
        $this->writer()->tool(CampaignSaveDraftTool::class, ['type' => 'sms', 'subject' => 'X', 'sections' => []])
            ->assertHasErrors(['Escolhe um tipo de campanha que exista.']);
        $this->writer()->tool(CampaignSaveDraftTool::class, ['id' => $campaign->id, 'subject' => '', 'sections' => []])
            ->assertHasErrors();
        $this->writer()->tool(CampaignSaveDraftTool::class, ['id' => $campaign->id, 'subject' => str_repeat('a', 151), 'sections' => []])
            ->assertHasErrors();

        $campaign->refresh();
        $this->assertSame('Saldos', $campaign->subject);
        $this->assertSame(CampaignType::PROMO, $campaign->type);
        $this->assertSame(1, Newsletter::query()->count());

        // Uma agendada que muda volta a rascunho, e a resposta di-lo.
        $campaign->forceFill(['status' => Newsletter::STATUS_SCHEDULED, 'scheduled_at' => '2026-12-12 10:00:00'])->save();
        $this->writer()->tool(CampaignSaveDraftTool::class, [
            'id' => $campaign->id,
            'subject' => 'Saldos de inverno',
            'sections' => [['type' => 'heading', 'text' => 'Saldos']],
        ])
            ->assertOk()
            ->assertSee('Deixou de estar agendada')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('id', $campaign->id)
                ->where('status', Newsletter::STATUS_DRAFT)
                // Sem tipo nem segmento ficam os gravados.
                ->where('type', CampaignType::PROMO)
                ->where('segment', ['key' => CampaignSegment::NEVER_BOUGHT])
                ->where('reverted_to_draft', true)
                ->etc());

        $campaign->refresh();
        $this->assertSame('Saldos de inverno', $campaign->subject);
        $this->assertStillDraft($campaign);

        // Uma que ja saiu (ou cancelada) nao se muda.
        $sent = $this->campaign(CampaignType::PROMO, ['status' => Newsletter::STATUS_SENT, 'subject' => 'Saiu']);
        $this->writer()->tool(CampaignSaveDraftTool::class, ['id' => $sent->id, 'subject' => 'Outro', 'sections' => []])
            ->assertHasErrors(['já não se muda']);
        $this->assertSame('Saiu', $sent->fresh()->subject);

        $this->writer()->tool(CampaignSaveDraftTool::class, ['id' => 9999, 'subject' => 'X', 'sections' => []])
            ->assertHasErrors(['Campanha desconhecida']);
    }

    public function test_schedule_first_call_writes_nothing_and_returns_a_token(): void
    {
        $this->audience();
        $campaign = $this->campaign();

        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertOk()
            ->assertDontSee('@')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('id', $campaign->id)
                ->where('scheduled_at', '2026-12-12 10:00')
                ->where('sentence', 'Vai para 2 pessoas, sábado, 12 de dezembro, às 10h00; 1 salta (1 sem base).')
                ->where('recipients', 2)
                ->where('monthly_warning', null)
                ->whereType('confirmacao', 'string')
                ->where('expira_em', '2026-12-02 10:10')
                ->etc());

        $this->assertStillDraft($campaign);

        // Com fuso, conta o fuso; sem ele, e a hora de Lisboa (tambem no verao).
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00:00+01:00'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('scheduled_at', '2026-12-12 09:00')->etc());
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T15:30Z'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('scheduled_at', '2026-12-12 15:30')->etc());

        // As regras do backoffice: fora das horas, em cima da hora, mal escrito.
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T20:00'])
            ->assertHasErrors(['Escolhe uma hora entre as 9h00 e as 19h59 (hora de Lisboa).']);
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-02T10:05'])
            ->assertHasErrors(['Agenda com pelo menos 10 minutos de antecedência.']);
        foreach (['amanhã às 10h', '12/12/2026 10:00', '2026-02-30T10:00', ''] as $bad) {
            $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => $bad])->assertHasErrors();
        }

        $this->assertStillDraft($campaign);

        // A newsletter (o tipo) avisa se a ultima saiu ha menos de 25 dias.
        $this->campaign(CampaignType::NEWSLETTER, ['status' => Newsletter::STATUS_SENT, 'started_at' => '2026-11-25 10:00:00']);
        $monthly = $this->campaign(CampaignType::NEWSLETTER);
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $monthly->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('monthly_warning.days', 7)
                ->whereType('monthly_warning.message', 'string')
                ->etc());
        $this->assertStillDraft($monthly);
    }

    public function test_schedule_first_call_shows_the_content_it_binds(): void
    {
        $this->audience();
        // O email da loja vai no rodape do email, que aqui fica de fora.
        app(SettingService::class)->set(StoreSettings::KEY_CONTACT_EMAIL, 'loja@exemplo.pt');
        $campaign = $this->campaign(CampaignType::PROMO, [
            'preheader' => 'So esta semana',
            'sections' => [
                ['type' => 'heading', 'text' => 'Natal'],
                ['type' => 'text', 'html' => '<p>Um pinheiro azul de vidro para cada casa.</p>'],
            ],
        ]);

        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertOk()
            ->assertSee('Um pinheiro azul de vidro para cada casa.')
            ->assertSee('o assunto, o conteúdo')
            ->assertDontSee('@')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('subject', 'Promo de Natal')
                ->where('preheader', 'So esta semana')
                ->where('text', "NATAL\n\nUm pinheiro azul de vidro para cada casa.")
                ->etc());

        $this->assertStillDraft($campaign);
    }

    public function test_schedule_refuses_a_campaign_nobody_would_receive(): void
    {
        // So a inscricao v1, que nao aceita promocoes: 0 pessoas.
        NewsletterSubscription::factory()->legacy()->create();
        $campaign = $this->campaign();

        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertHasErrors([NewsletterSender::NO_RECIPIENTS]);

        $this->assertStillDraft($campaign);
    }

    public function test_schedule_second_call_with_the_token_schedules(): void
    {
        $this->audience();
        $campaign = $this->campaign();
        $token = $this->ask($campaign);

        // Uma confirmacao inventada nao agenda.
        $this->confirm($campaign, str_repeat('x', 40))->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);

        $this->confirm($campaign, $token)
            ->assertOk()
            ->assertSee('Agendada. Vai para 2 pessoas, sábado, 12 de dezembro, às 10h00; 1 salta (1 sem base).')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('id', $campaign->id)
                ->where('status', Newsletter::STATUS_SCHEDULED)
                ->where('scheduled_at', '2026-12-12 10:00')
                ->etc());

        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->status);
        $this->assertSame('2026-12-12 10:00:00', $campaign->scheduled_at?->format('Y-m-d H:i:s'));
        // Agendar nao envia nem cria linhas: isso e do agendador.
        $this->assertDatabaseCount('outbound_emails', 0);

        // No verao a hora escrita e a de Lisboa (UTC+1).
        CarbonImmutable::setTestNow('2026-06-01 10:00:00');
        $summer = $this->campaign();
        $this->confirm($summer, $this->ask($summer, '2026-06-10T09:30'), '2026-06-10T09:30')->assertOk();
        $this->assertSame('2026-06-10 08:30:00', $summer->fresh()->scheduled_at?->format('Y-m-d H:i:s'));
    }

    public function test_schedule_token_fails_if_content_or_count_or_date_changed(): void
    {
        $this->audience();
        $campaign = $this->campaign();

        // O conteudo mudou entre os dois passos: recusa, nada muda.
        $token = $this->ask($campaign);
        $campaign->forceFill(['subject' => 'Outro assunto'])->save();
        $this->confirm($campaign, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);

        // As seccoes.
        $token = $this->ask($campaign);
        $campaign->forceFill(['sections' => [['type' => 'heading', 'text' => 'Outro']]])->save();
        $this->confirm($campaign, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);

        // O segmento.
        $token = $this->ask($campaign);
        $campaign->forceFill(['segment' => ['key' => CampaignSegment::NEVER_BOUGHT]])->save();
        $this->confirm($campaign, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);

        // Mais uma pessoa na lista.
        $token = $this->ask($campaign);
        NewsletterSubscription::factory()->create();
        $this->confirm($campaign, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);

        // Outra hora.
        $token = $this->ask($campaign);
        $this->confirm($campaign, $token, '2026-12-12T11:00')->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);

        // Outra campanha, igual em tudo o resto.
        $token = $this->ask($campaign);
        $twin = $this->campaign(CampaignType::PROMO, [
            'subject' => $campaign->subject,
            'sections' => $campaign->sections,
            'segment' => $campaign->segment,
        ]);
        $this->confirm($twin, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($twin);

        // Outra conta.
        $token = $this->ask($campaign);
        $other = User::factory()->admin()->create();
        $this->confirm($campaign, $token, as: $other)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);

        // E a confirmacao gasta-se mesmo quando nao bate certo.
        $token = $this->ask($campaign);
        $this->confirm($campaign, $token, '2026-12-12T11:00')->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->confirm($campaign, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);
    }

    public function test_schedule_token_is_single_use_and_expires_in_ten_minutes(): void
    {
        $this->audience();
        $campaign = $this->campaign();

        // Passados 10 minutos: recusa.
        $token = $this->ask($campaign);
        $this->travel(11)->minutes();
        $this->confirm($campaign, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);

        // Dentro dos 10 minutos: agenda; e o mesmo token nao volta a servir.
        $token = $this->ask($campaign);
        $this->travel(9)->minutes();
        $this->confirm($campaign, $token)->assertOk();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->fresh()->status);

        $this->confirm($campaign, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
    }

    public function test_schedule_refuses_content_saved_after_the_confirmation_is_spent(): void
    {
        $this->audience();
        $campaign = $this->campaign();
        $token = $this->ask($campaign);

        // Uma gravacao (o editor ou o campaign_save_draft) que entra depois
        // de a confirmacao se gastar e antes de se agendar: o conteudo B nao
        // pode sair com o sim dado ao A.
        Event::listen(CacheHit::class, function (CacheHit $event) use ($campaign): void {
            if (str_starts_with($event->key, 'mcp:campaign-schedule:')) {
                DB::table('newsletters')->where('id', $campaign->id)->update(['subject' => 'Conteúdo B']);
            }
        });

        $this->confirm($campaign, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);

        $this->assertStillDraft($campaign);
        $this->assertSame('Conteúdo B', $campaign->subject);
    }

    public function test_schedule_token_fails_if_a_monthly_warning_appears(): void
    {
        $this->audience();
        $monthly = $this->campaign(CampaignType::NEWSLETTER);

        // Sem newsletter recente, o primeiro passo nao avisa.
        $token = $this->ask($monthly);

        // Entretanto sai outra newsletter: o que o dono viu ja nao e verdade.
        $this->campaign(CampaignType::NEWSLETTER, ['status' => Newsletter::STATUS_SENT, 'started_at' => '2026-12-02 09:00:00']);

        $this->confirm($monthly, $token)->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($monthly);
    }

    public function test_schedule_confirmation_is_bound_to_the_token(): void
    {
        $this->audience();
        $campaign = $this->campaign();

        // Emitida com o token A, recusada com o token B da mesma conta.
        $confirmation = $this->askWithToken($campaign, 'token-a');
        $this->writerWithToken('token-b')->tool(CampaignScheduleTool::class, [
            'id' => $campaign->id,
            'scheduled_at' => '2026-12-12T10:00',
            'confirmacao' => $confirmation,
        ])->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertStillDraft($campaign);

        // Com o mesmo token, agenda.
        $confirmation = $this->askWithToken($campaign, 'token-a');
        $this->writerWithToken('token-a')->tool(CampaignScheduleTool::class, [
            'id' => $campaign->id,
            'scheduled_at' => '2026-12-12T10:00',
            'confirmacao' => $confirmation,
        ])->assertOk();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->fresh()->status);
    }

    public function test_send_test_limit_is_per_token(): void
    {
        Mail::fake();
        $campaign = $this->campaign();

        for ($i = 0; $i < CampaignSendTestTool::PER_HOUR; $i++) {
            $this->writerWithToken('token-a')->tool(CampaignSendTestTool::class, ['id' => $campaign->id])->assertOk();
        }

        $this->writerWithToken('token-a')->tool(CampaignSendTestTool::class, ['id' => $campaign->id])->assertHasErrors(['testes']);

        // Outra chave da mesma conta tem o seu limite.
        $this->writerWithToken('token-b')->tool(CampaignSendTestTool::class, ['id' => $campaign->id])->assertOk();

        Mail::assertSent(NewsletterMail::class, CampaignSendTestTool::PER_HOUR + 1);
    }

    public function test_schedule_refuses_an_impossible_offset(): void
    {
        Exceptions::fake();
        $this->audience();
        $campaign = $this->campaign();

        foreach (['2026-12-12T10:00+99:99', '2026-12-12T10:00-15:00', '2026-12-12T10:00+01:60', '2026-12-12T10:00+9999'] as $bad) {
            $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => $bad])
                ->assertHasErrors([CampaignScheduleTool::BAD_DATE]);
        }

        // Um fuso que existe continua a servir.
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00-01:00'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('scheduled_at', '2026-12-12 11:00')->etc());

        Exceptions::assertNothingReported();
        $this->assertStillDraft($campaign);
    }

    public function test_send_test_goes_only_to_the_token_owner(): void
    {
        Mail::fake();
        $this->audience();
        $campaign = $this->campaign(CampaignType::CUSTOMERS, ['subject' => 'Clientes']);
        $shop = rtrim((string) config('app.url'), '/').'/';

        // Um destinatario nos argumentos nao conta: vai para quem tem a chave.
        $this->writer()->tool(CampaignSendTestTool::class, ['id' => $campaign->id, 'email' => 'outro@exemplo.pt'])
            ->assertOk()
            ->assertDontSee('@');

        Mail::assertSent(NewsletterMail::class, 1);
        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->subject === '[Teste] Clientes'
            && $mail->hasTo('rita.admin@exemplo.pt')
            && count($mail->to) === 1
            && $mail->family === EmailFamily::CUSTOMER
            && $mail->kind === 'campaign_customers'
            && $mail->unsubscribeUrl === $shop
            && $mail->preferencesUrl === null);
        Mail::assertNotSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo('outro@exemplo.pt'));

        // Nao mexe na campanha nem na caixa de saida.
        $this->assertStillDraft($campaign);
        $this->assertDatabaseCount('outbound_emails', 0);

        // Dez por hora por chave.
        for ($i = 1; $i < CampaignSendTestTool::PER_HOUR; $i++) {
            $this->travel(1)->minutes();
            $this->writer()->tool(CampaignSendTestTool::class, ['id' => $campaign->id])->assertOk();
        }

        $this->travel(1)->minutes();
        $this->writer()->tool(CampaignSendTestTool::class, ['id' => $campaign->id])->assertHasErrors(['testes']);
        Mail::assertSent(NewsletterMail::class, CampaignSendTestTool::PER_HOUR);

        // Passada a hora, volta a dar.
        $this->travel(61)->minutes();
        $this->writer()->tool(CampaignSendTestTool::class, ['id' => $campaign->id])->assertOk();
        Mail::assertSent(NewsletterMail::class, CampaignSendTestTool::PER_HOUR + 1);

        $this->writer()->tool(CampaignSendTestTool::class, ['id' => 9999])->assertHasErrors(['Campanha desconhecida']);
    }

    public function test_cancel_tool_cancels_only_scheduled(): void
    {
        $scheduled = $this->campaign(CampaignType::LAUNCH, [
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-12 10:00:00',
        ]);
        $draft = $this->campaign(CampaignType::LAUNCH);

        $this->writer()->tool(CampaignCancelTool::class, ['id' => $scheduled->id])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('id', $scheduled->id)
                ->where('status', Newsletter::STATUS_CANCELLED)
                ->etc());

        $scheduled->refresh();
        $this->assertSame(Newsletter::STATUS_CANCELLED, $scheduled->status);
        $this->assertNotNull($scheduled->cancelled_at);

        // Um rascunho (e a ja cancelada) nao se cancela.
        $this->writer()->tool(CampaignCancelTool::class, ['id' => $draft->id])
            ->assertHasErrors(['Só se cancela uma campanha agendada']);
        $this->assertSame(Newsletter::STATUS_DRAFT, $draft->fresh()->status);
        $this->writer()->tool(CampaignCancelTool::class, ['id' => $scheduled->id])->assertHasErrors();

        $this->writer()->tool(CampaignCancelTool::class, ['id' => 9999])->assertHasErrors(['Campanha desconhecida']);
    }

    public function test_marketing_overview_lists_the_scheduled_campaigns(): void
    {
        $scheduled = $this->campaign(CampaignType::LAUNCH, [
            'subject' => 'Lançamento',
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-12 10:00:00',
        ]);
        $this->campaign();

        $this->reader()->tool(MarketingOverviewTool::class)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->has('campaigns_scheduled', 1)
                ->where('campaigns_scheduled.0.id', $scheduled->id)
                ->where('campaigns_scheduled.0.type', CampaignType::LAUNCH)
                ->where('campaigns_scheduled.0.scheduled_at', '2026-12-12 10:00')
                ->etc());
    }

    public function test_read_key_sees_the_read_tools_only(): void
    {
        config(['mcp.enabled' => true]);
        app(ClientRepository::class)->createPersonalAccessGrantClient('Chaves de API do 12studio', 'users');
        $listing = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) []];

        $names = function (string $access) use ($listing): array {
            // Uma conta por pedido: o guard guarda o utilizador (e o scope) do pedido anterior.
            $token = app(ApiKeyService::class)->create(User::factory()->admin()->create(), 'Teste', $access, 30)['token'];
            $this->app['auth']->forgetGuards();

            return collect($this->postJson('/mcp', $listing, [
                'Accept' => 'application/json, text/event-stream',
                'Authorization' => "Bearer {$token}",
            ])->assertOk()->json('result.tools'))->pluck('name')->all();
        };

        $writeTools = ['campaign_save_draft', 'campaign_send_test', 'campaign_schedule', 'campaign_cancel'];

        $read = $names(ApiKeyService::ACCESS_READ);
        $this->assertContains('campaigns_list', $read);
        $this->assertContains('campaign_get', $read);
        foreach ($writeTools as $tool) {
            $this->assertNotContains($tool, $read);
        }

        $write = $names(ApiKeyService::ACCESS_WRITE);
        foreach ($writeTools as $tool) {
            $this->assertContains($tool, $write);
        }

        // "Enviar agora" nao existe no MCP.
        $campaignTools = array_values(array_filter($write, fn (string $name): bool => str_starts_with($name, 'campaign')));
        $this->assertEqualsCanonicalizing(['campaigns_list', 'campaign_get', ...$writeTools], $campaignTools);

        $draft = $this->campaign();
        $this->reader()->tool(CampaignSaveDraftTool::class, ['id' => $draft->id, 'subject' => 'X', 'sections' => []])->assertNotRegistered();
        $this->reader()->tool(CampaignScheduleTool::class, ['id' => $draft->id, 'scheduled_at' => '2026-12-12T10:00'])->assertNotRegistered();
        $this->reader()->tool(CampaignSendTestTool::class, ['id' => $draft->id])->assertNotRegistered();
        $this->reader()->tool(CampaignCancelTool::class, ['id' => $draft->id])->assertNotRegistered();
    }
}
