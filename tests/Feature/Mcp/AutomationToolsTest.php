<?php

namespace Tests\Feature\Mcp;

use App\Automations\AbandonedCartAutomation;
use App\Automations\AbandonedPaymentAutomation;
use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\RepeatOfferAutomation;
use App\Email\EmailFamily;
use App\Email\Templates\EmailTemplates;
use App\Mcp\McpAuditor;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\AutomationsListTool;
use App\Mcp\Tools\StudioTool;
use App\Mcp\Tools\Write\AutomationDisableTool;
use App\Mcp\Tools\Write\AutomationEnableTool;
use App\Models\Automation as AutomationState;
use App\Models\EmailLink;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use RuntimeException;
use Tests\Feature\Automations\TestAutomation;
use Tests\TestCase;

/**
 * As automacoes pelo MCP: listar (sem emails), ligar em dois passos (a
 * confirmacao presa a contagem, aos templates, a conta e ao token) e
 * desligar num so passo.
 */
class AutomationToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private TestAutomation $automation;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->admin = User::factory()->admin()->create(['name' => 'Rita Admin']);

        // A de teste, com um template do catalogo (para a versao contar).
        $this->automation = new class extends TestAutomation
        {
            public function templateKeys(): array
            {
                return ['win_back'];
            }
        };
        $this->automations()->register($this->automation);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function writer(?User $as = null): PendingTestResponse
    {
        $as ??= $this->admin;
        Passport::actingAs($as, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($as);
    }

    private function reader(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read']);

        return StudioServer::actingAs($this->admin);
    }

    private function candidate(int $subjectId, string $email): AutomationCandidate
    {
        return new AutomationCandidate('order', $subjectId, 1, $email, EmailFamily::CUSTOMER, CarbonImmutable::now());
    }

    /** O primeiro passo do `automation_enable`: devolve a confirmacao. */
    private function ask(string $key, ?User $as = null): string
    {
        $token = null;

        $this->writer($as)->tool(AutomationEnableTool::class, ['key' => $key])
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

    public function test_o_mcp_ja_nao_mostra_o_interruptor_da_rota_b(): void
    {
        $this->reader()->tool(AutomationsListTool::class)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->missing('cart_reminder_without_consent')
                ->etc());
    }

    public function test_list_has_no_emails(): void
    {
        $this->automations()->enable(TestAutomation::KEY, $this->admin);
        $this->automations()->schedule($this->automation, $this->candidate(1, 'ana@exemplo.pt'));
        $outbound = OutboundEmail::query()->sole();
        $outbound->forceFill(['status' => OutboundEmail::STATUS_SENT, 'sent_at' => now()])->save();
        // Um link com dois cliques e uma compra paga atribuida a este email.
        EmailLink::factory()->create(['outbound_email_id' => $outbound->id, 'clicks' => 2]);
        Order::factory()->paid()->channel('website')->create(['total_cents' => 4200])
            ->forceFill(['attribution_source_type' => OutboundEmail::SOURCE_AUTOMATION, 'attribution_source_id' => $outbound->source_id])
            ->save();
        $this->automation->candidates = [
            $this->candidate(1, 'ana@exemplo.pt'),
            $this->candidate(2, 'rui@exemplo.pt'),
            $this->candidate(3, 'eva@exemplo.pt'),
        ];
        // A de teste fica no fim, depois das do codigo.
        $test = count(Automations::AUTOMATIONS);

        $this->reader()->tool(AutomationsListTool::class)
            ->assertOk()
            ->assertDontSee('@exemplo.pt')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('stats_days', 30)
                ->where('click_tracking', false)
                ->has('automations', count(Automations::AUTOMATIONS) + 1)
                ->where('automations.0.key', RepeatOfferAutomation::KEY)
                ->where('automations.0.enabled', false)
                ->where('automations.0.external', true)
                ->where('automations.0.templates.0', ['key' => 'repeat_offer', 'label' => 'Oferta para voltar a comprar', 'version' => 0])
                ->where("automations.{$test}.key", TestAutomation::KEY)
                ->where("automations.{$test}.label", 'Automação de teste')
                ->where("automations.{$test}.description", 'Só existe nos testes.')
                ->where("automations.{$test}.families", [EmailFamily::CUSTOMER])
                ->where("automations.{$test}.enabled", true)
                ->where("automations.{$test}.external", false)
                ->where("automations.{$test}.enabled_at", '2026-12-02 10:00')
                ->where("automations.{$test}.enabled_by", 'Rita Admin')
                ->where("automations.{$test}.templates.0.key", 'win_back')
                ->where("automations.{$test}.templates.0.version", 0)
                ->where("automations.{$test}.due_count", 2)
                ->where("automations.{$test}.stats", ['scheduled' => 1, 'sent' => 1, 'waiting' => 0, 'skipped' => []])
                ->where("automations.{$test}.results", ['clickers' => 1, 'clicks' => 2, 'orders' => 1, 'revenue_cents' => 4200])
                ->where('automations.0.results', ['clickers' => 0, 'clicks' => 0, 'orders' => 0, 'revenue_cents' => 0])
                ->etc());
    }

    public function test_list_gives_every_family_an_automation_can_send_as(): void
    {
        $rows = [];

        $this->reader()->tool(AutomationsListTool::class)
            ->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$rows): void {
                $rows = collect($json->toArray()['automations'])->keyBy('key')->all();
                $json->etc();
            });

        // O pagamento e o carrinho abandonados saem como cliente ou, a quem
        // ainda nao e cliente, como marketing, ou como lembrete unico do carrinho.
        $this->assertSame([EmailFamily::CUSTOMER, EmailFamily::MARKETING, EmailFamily::REMINDER], $rows[AbandonedPaymentAutomation::KEY]['families']);
        $this->assertSame([EmailFamily::CUSTOMER, EmailFamily::MARKETING, EmailFamily::REMINDER], $rows[AbandonedCartAutomation::KEY]['families']);
        $this->assertSame([EmailFamily::CUSTOMER], $rows[RepeatOfferAutomation::KEY]['families']);
        $this->assertArrayNotHasKey('family', $rows[RepeatOfferAutomation::KEY]);

        // A descricao para o agente tambem fala do `reminder`: so a quem
        // marcou a caixa (a rota (b) saiu).
        $description = app(AutomationsListTool::class)->description();
        $this->assertStringContainsString('"reminder"', $description);
        $this->assertStringContainsString('só o recebe se marcou a caixa no checkout', $description);
        $this->assertStringNotContainsString('interruptor ligado', $description);
        $this->assertStringNotContainsString('cart_reminder_without_consent', $description);
        $this->assertStringContainsString('ou a um visitante que marcou a caixa no finalizar', $rows[AbandonedCartAutomation::KEY]['description']);
    }

    public function test_list_survives_a_failing_count(): void
    {
        Exceptions::fake();
        $this->automations()->register(new class extends TestAutomation
        {
            public function due(CarbonImmutable $now): iterable
            {
                throw new RuntimeException('A consulta rebentou com ana@exemplo.pt.');
            }
        });
        $test = count(Automations::AUTOMATIONS);

        $this->reader()->tool(AutomationsListTool::class)
            ->assertOk()
            ->assertDontSee('@exemplo.pt')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('automations.0.due_count', 0)
                ->where("automations.{$test}.key", TestAutomation::KEY)
                ->where("automations.{$test}.due_count", null)
                ->etc());

        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), TestAutomation::KEY)
            && ! str_contains($exception->getMessage(), '@'));
    }

    public function test_enable_needs_the_second_call_with_the_token(): void
    {
        $this->automation->candidates = [$this->candidate(1, 'ana@exemplo.pt'), $this->candidate(2, 'rui@exemplo.pt')];

        $token = null;

        // O primeiro passo mostra o que esta em jogo e nao liga nada.
        $this->writer()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY])
            ->assertOk()
            ->assertDontSee('@exemplo.pt')
            ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                $json->where('key', TestAutomation::KEY)
                    ->where('label', 'Automação de teste')
                    ->where('due_count', 2)
                    ->where('templates.0.key', 'win_back')
                    ->where('templates.0.version', 0)
                    ->whereType('templates.0.subject', 'string')
                    ->whereType('confirmacao', 'string')
                    ->has('expira_em')
                    ->etc();
            });

        $this->assertIsString($token);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));
        $this->assertDatabaseCount('automations', 0);

        // Uma confirmacao inventada nao liga.
        $this->writer()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY, 'confirmacao' => str_repeat('x', 40)])
            ->assertHasErrors([AutomationEnableTool::EXPIRED_MESSAGE]);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        $this->writer()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY, 'confirmacao' => $token])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('key', TestAutomation::KEY)
                ->where('enabled', true)
                ->etc());

        $this->assertTrue($this->automations()->enabled(TestAutomation::KEY));
        $state = AutomationState::query()->sole();
        $this->assertSame($this->admin->id, $state->enabled_by);
        $this->assertSame('2026-12-02 10:00:00', $state->enabled_at?->format('Y-m-d H:i:s'));
        // Ligar nao agenda nada: isso e do varrimento.
        $this->assertDatabaseCount('automation_runs', 0);

        // Ja ligada: nada a confirmar, nada muda.
        $this->writer()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY])
            ->assertOk()
            ->assertSee('já está ligada')
            ->assertStructuredContent(fn (AssertableJson $json) => $json->missing('confirmacao')->etc());

        // A de interruptor proprio liga-se nas definicoes da montra.
        $offers = $this->ask(RepeatOfferAutomation::KEY);
        $this->writer()->tool(AutomationEnableTool::class, ['key' => RepeatOfferAutomation::KEY, 'confirmacao' => $offers])->assertOk();
        $this->assertTrue(app(StoreSettings::class)->offers()['enabled']);

        // Uma chave fora da lista e um erro.
        $this->writer()->tool(AutomationEnableTool::class, ['key' => 'nao_existe'])->assertHasErrors();
    }

    public function test_token_is_single_use_and_bound_to_count_and_templates(): void
    {
        $this->automation->candidates = [$this->candidate(1, 'ana@exemplo.pt')];

        // A contagem mudou entre os dois passos: recusa, nada muda.
        $token = $this->ask(TestAutomation::KEY);
        $this->automation->candidates[] = $this->candidate(2, 'rui@exemplo.pt');
        $this->writer()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY, 'confirmacao' => $token])
            ->assertHasErrors([AutomationEnableTool::EXPIRED_MESSAGE]);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        // E o token gastou-se: nem com a contagem de volta serve.
        array_pop($this->automation->candidates);
        $this->writer()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY, 'confirmacao' => $token])
            ->assertHasErrors([AutomationEnableTool::EXPIRED_MESSAGE]);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        // Um template gravado entre os dois passos: recusa.
        $token = $this->ask(TestAutomation::KEY);
        app(EmailTemplates::class)->saveLayered('win_back', ['subject' => 'Outro assunto'], 0, $this->admin);
        $this->writer()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY, 'confirmacao' => $token])
            ->assertHasErrors([AutomationEnableTool::EXPIRED_MESSAGE]);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        // Outra conta: recusa.
        $token = $this->ask(TestAutomation::KEY);
        $other = User::factory()->admin()->create();
        $this->writer($other)->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY, 'confirmacao' => $token])
            ->assertHasErrors([AutomationEnableTool::EXPIRED_MESSAGE]);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        // Para outra automacao: recusa.
        $token = $this->ask(TestAutomation::KEY);
        $this->writer()->tool(AutomationEnableTool::class, ['key' => RepeatOfferAutomation::KEY, 'confirmacao' => $token])
            ->assertHasErrors([AutomationEnableTool::EXPIRED_MESSAGE]);
        $this->assertFalse(app(StoreSettings::class)->offers()['enabled']);

        // Passados 10 minutos: recusa.
        $token = $this->ask(TestAutomation::KEY);
        $this->travel(11)->minutes();
        $this->writer()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY, 'confirmacao' => $token])
            ->assertHasErrors([AutomationEnableTool::EXPIRED_MESSAGE]);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        // Com tudo igual, liga; e o mesmo token nao volta a servir.
        $token = $this->ask(TestAutomation::KEY);
        $this->writer()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY, 'confirmacao' => $token])->assertOk();
        $this->assertTrue($this->automations()->enabled(TestAutomation::KEY));

        $this->automations()->disable(TestAutomation::KEY, null);
        $this->writer()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY, 'confirmacao' => $token])
            ->assertHasErrors([AutomationEnableTool::EXPIRED_MESSAGE]);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));
    }

    public function test_disable_in_one_call(): void
    {
        $this->automations()->enable(TestAutomation::KEY, null);

        $this->writer()->tool(AutomationDisableTool::class, ['key' => TestAutomation::KEY])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('key', TestAutomation::KEY)
                ->where('enabled', false)
                ->missing('note')
                ->etc());

        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));
        $state = AutomationState::query()->sole();
        $this->assertNull($state->enabled_at);
        $this->assertSame($this->admin->id, $state->enabled_by);

        // Outra vez: nada muda, sem erro.
        $this->writer()->tool(AutomationDisableTool::class, ['key' => TestAutomation::KEY])
            ->assertOk()
            ->assertSee('já está desligada')
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('enabled', false)->etc());

        // A de interruptor proprio desliga-se nas definicoes da montra.
        // A resposta diz que tambem o desligou la.
        $this->automations()->enable(RepeatOfferAutomation::KEY, null);
        $this->writer()->tool(AutomationDisableTool::class, ['key' => RepeatOfferAutomation::KEY])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('enabled', false)
                ->where('note', AutomationDisableTool::EXTERNAL_NOTE)
                ->etc());
        $this->assertFalse(app(StoreSettings::class)->offers()['enabled']);

        $this->writer()->tool(AutomationDisableTool::class, ['key' => 'nao_existe'])->assertHasErrors();
    }

    public function test_write_scope_is_required(): void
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

        $read = $names(ApiKeyService::ACCESS_READ);
        $this->assertContains('automations_list', $read);
        $this->assertNotContains('automation_enable', $read);
        $this->assertNotContains('automation_disable', $read);

        $write = $names(ApiKeyService::ACCESS_WRITE);
        $this->assertContains('automation_enable', $write);
        $this->assertContains('automation_disable', $write);

        // Com uma chave de leitura, nem existem (`shouldRegister`)...
        $this->automation->candidates = [];
        $this->reader()->tool(AutomationEnableTool::class, ['key' => TestAutomation::KEY])->assertNotRegistered();
        $this->reader()->tool(AutomationDisableTool::class, ['key' => TestAutomation::KEY])->assertNotRegistered();

        // ...e chamadas a mao, por cima do registo, o `deny()` recusa e nada muda.
        $this->assertReadOnlyRefused(AutomationEnableTool::class);
        $this->assertDatabaseCount('automations', 0);

        $this->automations()->enable(TestAutomation::KEY, null);
        $this->assertReadOnlyRefused(AutomationDisableTool::class);
        $this->assertTrue($this->automations()->enabled(TestAutomation::KEY));
    }

    /**
     * Chama a ferramenta sem passar pelo servidor (que nem a mostra a uma
     * chave de leitura): so o `deny()` da `WriteTool` fica entre a chamada e
     * a escrita.
     *
     * @param  class-string<StudioTool>  $tool
     */
    private function assertReadOnlyRefused(string $tool): void
    {
        Passport::actingAs($this->admin, ['mcp:read']);

        $response = app($tool)->handle(new Request(['key' => TestAutomation::KEY]), app(McpAuditor::class));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertTrue($response->isError());
        $this->assertSame('Esta chave é só de leitura.', (string) $response->content());
    }
}
