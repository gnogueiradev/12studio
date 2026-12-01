<?php

namespace Tests\Feature\Mcp;

use App\Email\Templates\StaleTemplateException;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\TemplateGetTool;
use App\Mcp\Tools\Read\TemplatePreviewTool;
use App\Mcp\Tools\Read\TemplatesListTool;
use App\Mcp\Tools\Write\TemplateSaveTool;
use App\Models\EmailTemplate;
use App\Models\User;
use App\Services\ApiKeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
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

    private function writer(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($this->admin);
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

    public function test_save_validates_and_bumps_the_version(): void
    {
        $this->writer()->tool(TemplateSaveTool::class, [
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
        $this->writer()->tool(TemplateSaveTool::class, [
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
        ])->assertHasErrors();

        $this->assertSame(0, EmailTemplate::query()->count());
    }
}
