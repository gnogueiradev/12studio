<?php

namespace Tests\Feature\Mcp;

use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\TemplateGetTool;
use App\Mcp\Tools\Read\TemplatePreviewTool;
use App\Mcp\Tools\Read\TemplatesListTool;
use App\Mcp\Tools\Write\TemplateSaveTool;
use App\Models\EmailTemplate;
use App\Models\EmailTemplateRevision;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\TestCase;

class TemplateToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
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

    public function test_list_and_get_show_fields_and_variables(): void
    {
        EmailTemplate::query()->create(['type' => EmailTemplate::TYPE_BLOCKS, 'name' => 'Modelo de verão', 'content' => ['sections' => []]]);

        $this->reader()->tool(TemplatesListTool::class)
            ->assertOk()
            ->assertSee('order_confirmation')
            ->assertSee('Modelo de verão')
            ->assertStructuredContent(fn ($json) => $json
                ->where('templates.0.saved', false)
                ->where('templates.0.version', 0)
                ->has('models', 1)
                ->etc());

        $this->reader()->tool(TemplateGetTool::class, ['key' => 'order_confirmation'])
            ->assertOk()
            ->assertSee('subject_multibanco')
            ->assertSee('encomenda')
            ->assertStructuredContent(fn ($json) => $json
                ->where('key', 'order_confirmation')
                ->where('version', 0)
                ->has('fields.0.default')
                ->where('fields.0.saved', false)
                ->has('variables.0.example')
                ->etc());

        $this->reader()->tool(TemplateGetTool::class, ['key' => 'nao_existe'])->assertHasErrors();
    }

    public function test_preview_returns_subject_and_plain_text_from_sample_data(): void
    {
        $this->reader()->tool(TemplatePreviewTool::class, ['key' => 'order_confirmation'])
            ->assertOk()
            ->assertSee('2026-0042')
            ->assertDontSee('<html')
            ->assertStructuredContent(fn ($json) => $json
                ->where('sample', true)
                ->whereType('subject', 'string')
                ->whereType('text', 'string')
                ->etc());

        $this->reader()->tool(TemplatePreviewTool::class, ['key' => 'order_confirmation', 'variant' => 'multibanco'])
            ->assertOk()
            ->assertSee('12345');

        $this->reader()->tool(TemplatePreviewTool::class, ['key' => 'order_confirmation', 'variant' => 'x'])->assertHasErrors();
    }

    /**
     * O primeiro passo: devolve a confirmacao da pre-visualizacao.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function ask(array $arguments, ?User $as = null): string
    {
        $token = null;

        $this->writer($as)->tool(TemplateSaveTool::class, $arguments)
            ->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                $json->whereType('preview.subject', 'string')->whereType('preview.text', 'string')->has('expira_em')->etc();
            });

        $this->assertIsString($token);

        return $token;
    }

    /**
     * Os dois passos: pre-visualizar e confirmar.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function save(array $arguments): TestResponse
    {
        $token = $this->ask($arguments);

        return $this->writer()->tool(TemplateSaveTool::class, [...$arguments, 'confirmacao' => $token]);
    }

    public function test_template_save_confirmation_for_en_cannot_save_pt(): void
    {
        $arguments = ['key' => 'order_shipped', 'fields' => ['subject' => 'On its way {{encomenda}}'], 'version' => 0, 'locale' => 'en'];

        $this->writer()->tool(TemplateSaveTool::class, $arguments)
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('locale', 'en')
                ->where('preview.subject', 'On its way 2026-0042')
                ->etc());
        $token = $this->ask($arguments);

        // A mesma confirmacao, para o portugues ou sem lingua: recusada.
        $this->writer()->tool(TemplateSaveTool::class, [...$arguments, 'locale' => 'pt', 'confirmacao' => $token])
            ->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);
        $this->assertSame(0, EmailTemplate::query()->count());

        $token = $this->ask($arguments);
        $withoutLocale = $arguments;
        unset($withoutLocale['locale']);
        $this->writer()->tool(TemplateSaveTool::class, [...$withoutLocale, 'confirmacao' => $token])
            ->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);
        $this->assertSame(0, EmailTemplate::query()->count());

        // E com a lingua certa grava so o ingles.
        $token = $this->ask($arguments);
        $this->writer()->tool(TemplateSaveTool::class, [...$arguments, 'confirmacao' => $token])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('locale', 'en')->where('version', 1)->etc());

        $row = EmailTemplate::query()->sole();
        $this->assertSame('en', $row->locale);
        $this->assertSame(['subject' => 'On its way {{encomenda}}'], $row->content);

        $this->reader()->tool(TemplateGetTool::class, ['key' => 'order_shipped', 'locale' => 'en'])
            ->assertStructuredContent(fn ($json) => $json
                ->where('locale', 'en')
                ->where('version', 1)
                ->where('fields.0.value', 'On its way {{encomenda}}')
                ->where('fields.0.saved', true)
                ->etc());
        $this->reader()->tool(TemplateGetTool::class, ['key' => 'order_shipped'])
            ->assertStructuredContent(fn ($json) => $json->where('locale', 'pt')->where('version', 0)->where('fields.0.saved', false)->etc());
        $this->reader()->tool(TemplatePreviewTool::class, ['key' => 'order_shipped', 'locale' => 'en'])
            ->assertStructuredContent(fn ($json) => $json->where('locale', 'en')->where('subject', 'On its way 2026-0042')->etc());
        $this->reader()->tool(TemplatePreviewTool::class, ['key' => 'order_shipped'])
            ->assertStructuredContent(fn ($json) => $json->where('subject', 'A tua encomenda 2026-0042 seguiu viagem')->etc());

        // A lista mostra as linguas gravadas; `saved` e `version` sao os do portugues.
        $this->reader()->tool(TemplatesListTool::class)
            ->assertStructuredContent(fn ($json) => $json
                ->where('templates.2.key', 'order_shipped')
                ->where('templates.2.saved_locales', ['en'])
                ->where('templates.2.saved', false)
                ->where('templates.2.version', 0)
                ->where('templates.0.saved_locales', [])
                ->etc());
    }

    public function test_template_tools_reject_a_language_the_shop_does_not_have(): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);
        $arguments = ['key' => 'order_shipped', 'fields' => ['subject' => 'Bonjour'], 'version' => 0];

        foreach (['fr', 'xx'] as $locale) {
            $this->reader()->tool(TemplateGetTool::class, ['key' => 'order_shipped', 'locale' => $locale])->assertHasErrors();
            $this->reader()->tool(TemplatePreviewTool::class, ['key' => 'order_shipped', 'locale' => $locale])->assertHasErrors();
            $this->writer()->tool(TemplateSaveTool::class, [...$arguments, 'locale' => $locale])->assertHasErrors();
        }

        $this->assertSame(0, EmailTemplate::query()->count());

        // As que a loja tem continuam a funcionar.
        $this->reader()->tool(TemplateGetTool::class, ['key' => 'order_shipped', 'locale' => 'en'])->assertOk();
    }

    public function test_the_first_call_saves_nothing_and_previews_the_proposed_text(): void
    {
        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'order_confirmation',
            'fields' => ['subject' => 'Proposta {{encomenda}}', 'intro' => 'Texto **novo** com {{total}}.'],
            'version' => 0,
        ])->assertOk()
            ->assertSee('Nada foi gravado')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('preview.subject', 'Proposta 2026-0042')
                ->where('preview.text', fn (string $text): bool => str_contains($text, 'Texto **novo** com 42,50 €.'))
                ->where('outras_variantes.multibanco.subject', fn (string $subject): bool => str_contains($subject, '2026-0042'))
                ->whereType('confirmacao', 'string')
                ->etc());

        $this->assertSame(0, EmailTemplate::query()->count());
        $this->assertSame(0, EmailTemplateRevision::query()->count());

        // O que sai agora continua o mesmo.
        $this->reader()->tool(TemplatePreviewTool::class, ['key' => 'order_confirmation'])->assertDontSee('Proposta');
    }

    public function test_confirming_with_the_token_saves(): void
    {
        $this->save([
            'key' => 'order_shipped',
            'fields' => ['subject' => 'A caminho', 'intro' => ''],
            'version' => 0,
        ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('version', 1)->etc());

        $content = EmailTemplate::query()->where('key', 'order_shipped')->value('content');
        $this->assertSame(['subject' => 'A caminho', 'intro' => ''], $content);
    }

    public function test_the_token_is_refused_when_the_fields_change(): void
    {
        $token = $this->ask(['key' => 'order_shipped', 'fields' => ['intro' => ''], 'version' => 0]);

        // Outro texto, e ate a mesma chave sem o campo vazio, nao e o mesmo pedido.
        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'order_shipped',
            'fields' => ['intro' => 'Outra coisa'],
            'version' => 0,
            'confirmacao' => $token,
        ])->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);

        $token = $this->ask(['key' => 'order_shipped', 'fields' => ['intro' => ''], 'version' => 0]);

        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'order_shipped',
            'fields' => ['outro' => ''],
            'version' => 0,
            'confirmacao' => $token,
        ])->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);

        $this->assertSame(0, EmailTemplate::query()->count());
    }

    public function test_the_token_is_refused_when_the_version_changed(): void
    {
        $arguments = ['key' => 'order_shipped', 'fields' => ['subject' => 'Primeiro'], 'version' => 0];
        $token = $this->ask($arguments);

        // Entretanto, o backoffice grava.
        app(EmailTemplates::class)->saveLayered('order_shipped', ['subject' => 'Do backoffice'], 0, $this->admin);

        $this->writer()->tool(TemplateSaveTool::class, [...$arguments, 'confirmacao' => $token])
            ->assertHasErrors([StaleTemplateException::MESSAGE]);

        // E com a versao nova o token antigo tambem nao serve.
        $this->writer()->tool(TemplateSaveTool::class, [...$arguments, 'version' => 1, 'confirmacao' => $token])
            ->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);

        $this->assertSame('Do backoffice', EmailTemplate::query()->where('key', 'order_shipped')->value('content')['subject'] ?? null);
    }

    public function test_the_token_is_refused_for_another_user(): void
    {
        $arguments = ['key' => 'order_shipped', 'fields' => ['subject' => 'Meu'], 'version' => 0];
        $token = $this->ask($arguments);

        $other = User::factory()->admin()->create();

        $this->writer($other)->tool(TemplateSaveTool::class, [...$arguments, 'confirmacao' => $token])
            ->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);

        $this->assertSame(0, EmailTemplate::query()->count());
    }

    public function test_the_token_expires_after_ten_minutes(): void
    {
        $arguments = ['key' => 'order_shipped', 'fields' => ['subject' => 'Tarde'], 'version' => 0];
        $token = $this->ask($arguments);

        $this->travel(11)->minutes();

        $this->writer()->tool(TemplateSaveTool::class, [...$arguments, 'confirmacao' => $token])
            ->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);

        $this->assertSame(0, EmailTemplate::query()->count());
    }

    public function test_the_token_is_single_use(): void
    {
        $arguments = ['key' => 'order_shipped', 'fields' => ['subject' => 'Uma vez'], 'version' => 0];
        $token = $this->ask($arguments);

        $this->writer()->tool(TemplateSaveTool::class, [...$arguments, 'confirmacao' => $token])->assertOk();

        $this->writer()->tool(TemplateSaveTool::class, [...$arguments, 'version' => 1, 'confirmacao' => $token])
            ->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);

        $this->assertSame(1, EmailTemplate::query()->where('key', 'order_shipped')->value('version'));
    }

    public function test_empty_fields_are_a_clear_error(): void
    {
        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'order_shipped',
            'fields' => [],
            'version' => 0,
        ])->assertHasErrors(['Não há nada para gravar.']);
    }

    public function test_save_validates_and_bumps_the_version(): void
    {
        $this->save([
            'key' => 'order_confirmation',
            'fields' => ['subject' => 'Recebemos a encomenda {{encomenda}}'],
            'version' => 0,
        ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('version', 1)->etc());

        $this->assertSame(1, EmailTemplate::query()->where('key', 'order_confirmation')->value('version'));

        $this->writer()->tool(TemplatePreviewTool::class, ['key' => 'order_confirmation'])
            ->assertSee('Recebemos a encomenda');

        // Variavel fora da lista: erro da ferramenta, nada muda.
        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'order_confirmation',
            'fields' => ['subject' => 'Olá {{nao_existe}}'],
            'version' => 1,
        ])->assertHasErrors();

        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'order_confirmation',
            'fields' => ['campo_que_nao_existe' => 'x'],
            'version' => 1,
        ])->assertHasErrors();

        $this->assertSame(1, EmailTemplate::query()->where('key', 'order_confirmation')->value('version'));
    }

    public function test_save_with_a_stale_version_is_a_tool_error(): void
    {
        $this->save([
            'key' => 'order_shipped',
            'fields' => ['subject' => 'A caminho'],
            'version' => 0,
        ])->assertOk();

        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'order_shipped',
            'fields' => ['subject' => 'Outro assunto'],
            'version' => 0,
        ])->assertHasErrors([StaleTemplateException::MESSAGE]);

        $this->assertSame('A caminho', EmailTemplate::query()->where('key', 'order_shipped')->value('content')['subject'] ?? null);
    }

    public function test_read_only_tokens_see_three_tools_and_not_template_save(): void
    {
        $listing = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) []];
        config(['mcp.enabled' => true]);
        app(ClientRepository::class)->createPersonalAccessGrantClient('Chaves de API do 12studio', 'users');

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
        $this->assertSame(['templates_list', 'template_get', 'template_preview'], array_values(array_filter($read, fn (string $n): bool => str_starts_with($n, 'template'))));
        $this->assertNotContains('template_save', $read);
        $this->assertContains('template_save', $names(ApiKeyService::ACCESS_WRITE));

        // E mesmo chamada a mao, a ferramenta recusa e nada muda.
        $this->reader()->tool(TemplateSaveTool::class, [
            'key' => 'order_shipped',
            'fields' => ['subject' => 'x'],
            'version' => 0,
        ])->assertNotRegistered();

        $this->assertSame(0, EmailTemplate::query()->count());
    }
}
