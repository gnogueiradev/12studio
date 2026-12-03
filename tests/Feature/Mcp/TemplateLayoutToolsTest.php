<?php

namespace Tests\Feature\Mcp;

use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateLayouts;
use App\Http\Controllers\Admin\Marketing\EmailTemplateController;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\TemplateGetTool;
use App\Mcp\Tools\Read\TemplatesListTool;
use App\Mcp\Tools\Write\TemplateSaveTool;
use App\Models\EmailTemplate;
use App\Models\EmailTemplateRevision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * O layout dos templates das automacoes pelo MCP: ler (`template_get`,
 * `templates_list`), propor com `preview_url` e gravar (`template_save`, nos
 * mesmos dois passos dos campos).
 */
class TemplateLayoutToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** Um layout do carrinho com um titulo proprio antes dos artigos. */
    private const CART_LAYOUT = [
        ['type' => 'heading', 'text' => 'Ainda a pensar, {{nome}}?'],
        ['type' => 'intro'],
        ['type' => 'cart_items'],
        ['type' => 'recover_button'],
        ['type' => 'outro'],
    ];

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

    /**
     * O `preview_url` abre-se no browser, com a sessao do backoffice (a guarda
     * `web`), e nao com o token do MCP.
     */
    private function browser(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $this->actingAs($user, 'web');
    }

    /**
     * O primeiro passo: a confirmacao e o `preview_url`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{confirmacao: string, preview_url: string}
     */
    private function ask(array $arguments): array
    {
        $result = [];

        $this->writer()->tool(TemplateSaveTool::class, $arguments)
            ->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$result): void {
                $result = $json->toArray();
                $json->whereType('confirmacao', 'string')->whereType('preview_url', 'string')->etc();
            });

        return ['confirmacao' => $result['confirmacao'], 'preview_url' => $result['preview_url']];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function confirm(array $arguments, string $token): TestResponse
    {
        return $this->writer()->tool(TemplateSaveTool::class, [...$arguments, 'confirmacao' => $token]);
    }

    public function test_get_returns_the_default_layout_and_the_blocks_of_the_cart(): void
    {
        $this->reader()->tool(TemplateGetTool::class, ['key' => 'abandoned_cart'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('key', 'abandoned_cart')
                ->where('version', 0)
                ->has('fields.0.default')
                ->has('variables')
                ->where('layout_supported', true)
                ->where('layout', null)
                ->where('default_layout', TemplateLayouts::default('abandoned_cart'))
                ->where('blocks.recover_button.required', true)
                ->where('blocks.cart_items.required', true)
                ->where('blocks.title.required', false)
                ->where('sections', TemplateLayouts::sections('abandoned_cart'))
                ->whereType('section_shapes', 'string')
                ->etc());

        // Com um layout gravado nessa lingua, devolve-o.
        app(EmailTemplates::class)->saveLayered('abandoned_cart', [], 0, null, 'pt', TemplateLayouts::clean('abandoned_cart', self::CART_LAYOUT), true);

        $this->reader()->tool(TemplateGetTool::class, ['key' => 'abandoned_cart'])
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('version', 1)
                ->where('layout.0.type', 'heading')
                ->where('layout.0.text', 'Ainda a pensar, {{nome}}?')
                ->etc());
        $this->reader()->tool(TemplateGetTool::class, ['key' => 'abandoned_cart', 'locale' => 'en'])
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('layout', null)->etc());
    }

    public function test_get_says_a_transactional_template_has_no_layout(): void
    {
        $this->reader()->tool(TemplateGetTool::class, ['key' => 'order_confirmation'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('layout_supported', false)
                ->missing('layout')
                ->missing('default_layout')
                ->missing('blocks')
                ->missing('sections')
                ->has('fields')
                ->etc());
    }

    public function test_the_first_step_with_a_layout_saves_nothing_and_returns_a_preview_url(): void
    {
        $arguments = ['key' => 'abandoned_cart', 'layout' => self::CART_LAYOUT, 'version' => 0];

        $this->writer()->tool(TemplateSaveTool::class, $arguments)
            ->assertOk()
            ->assertSee('Nada foi gravado')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('preview.text', fn (string $text): bool => str_contains($text, 'AINDA A PENSAR, ANA'))
                ->where('preview_url', fn (string $url): bool => str_starts_with($url, url('/admin/marketing/templates/proposta/')))
                ->etc());

        $this->assertSame(0, EmailTemplate::query()->count());
        $this->assertSame(0, EmailTemplateRevision::query()->count());

        ['preview_url' => $url] = $this->ask($arguments);

        // O admin com sessao ve o HTML proposto, com os dados de exemplo.
        $this->browser($this->admin)->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Ainda a pensar, Ana')
            ->assertSee('Vaso Geométrico');

        // Quem nao e admin nao a ve.
        $this->browser(User::factory()->production()->create())->get($url)->assertForbidden();

        $this->assertSame(0, EmailTemplate::query()->count());
    }

    public function test_the_second_step_saves_the_layout_and_the_link_dies(): void
    {
        $arguments = ['key' => 'abandoned_cart', 'layout' => self::CART_LAYOUT, 'version' => 0];
        ['confirmacao' => $token, 'preview_url' => $url] = $this->ask($arguments);

        $this->confirm($arguments, $token)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('version', 1)->where('key', 'abandoned_cart')->etc());

        $row = EmailTemplate::query()->sole();
        $this->assertSame('pt', $row->locale);
        $this->assertSame(TemplateLayouts::clean('abandoned_cart', self::CART_LAYOUT), $row->content['layout'] ?? null);
        $this->assertSame(1, EmailTemplateRevision::query()->count());

        $this->browser($this->admin)->get($url)
            ->assertNotFound()
            ->assertSee(EmailTemplateController::PROPOSAL_GONE);
    }

    public function test_a_failed_second_step_also_kills_the_link(): void
    {
        $arguments = ['key' => 'abandoned_cart', 'layout' => self::CART_LAYOUT, 'version' => 0];
        ['confirmacao' => $token, 'preview_url' => $url] = $this->ask($arguments);

        // Outro layout no segundo passo: a confirmacao gasta-se e o link morre com ela.
        $changed = self::CART_LAYOUT;
        $changed[0]['text'] = 'Outro título';

        $this->confirm([...$arguments, 'layout' => $changed], $token)
            ->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);

        $this->browser($this->admin)->get($url)->assertNotFound();
        $this->assertSame(0, EmailTemplate::query()->count());
    }

    public function test_changing_the_layout_between_the_steps_is_refused(): void
    {
        $arguments = ['key' => 'abandoned_cart', 'layout' => self::CART_LAYOUT, 'version' => 0];
        $token = $this->ask($arguments)['confirmacao'];

        $changed = self::CART_LAYOUT;
        [$changed[2], $changed[3]] = [$changed[3], $changed[2]];

        $this->confirm([...$arguments, 'layout' => $changed], $token)
            ->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);

        // `layout: null` e "sem layout" nao sao o mesmo pedido.
        $fields = ['key' => 'abandoned_cart', 'fields' => ['subject' => 'Esqueceste-te de algo?'], 'version' => 0];
        $token = $this->ask([...$fields, 'layout' => null])['confirmacao'];

        $this->confirm($fields, $token)->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);

        // Nem campos so, com um layout acrescentado no segundo passo.
        $token = $this->ask($fields)['confirmacao'];

        $this->confirm([...$fields, 'layout' => self::CART_LAYOUT], $token)->assertHasErrors([TemplateSaveTool::EXPIRED_MESSAGE]);

        $this->assertSame(0, EmailTemplate::query()->count());
    }

    public function test_an_invalid_layout_is_refused_with_the_message_of_the_layouts(): void
    {
        // Sem o bloco obrigatorio.
        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'abandoned_cart',
            'layout' => [['type' => 'title'], ['type' => 'cart_items']],
            'version' => 0,
        ])->assertHasErrors(['Falta o bloco obrigatório «Botão para retomar a compra».']);

        // Um bloco de outro template.
        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'win_back',
            'layout' => [['type' => 'cart_items']],
            'version' => 0,
        ])->assertHasErrors(['O bloco «cart_items» não existe neste template.']);

        // Uma seccao que o template nao aceita: sem falar em campanhas.
        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'review_request',
            'layout' => [['type' => 'review_button'], ['type' => 'products', 'product_ids' => [1]]],
            'version' => 0,
        ])->assertHasErrors(['Este bloco não serve neste template.']);

        // Um template sem layout.
        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'order_confirmation',
            'layout' => [['type' => 'title']],
            'version' => 0,
        ])->assertHasErrors(['Este template não aceita layout.']);
        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'order_confirmation',
            'layout' => null,
            'version' => 0,
        ])->assertHasErrors(['Este template não aceita layout.']);

        // Nem campos nem layout.
        $this->writer()->tool(TemplateSaveTool::class, ['key' => 'abandoned_cart', 'version' => 0])
            ->assertHasErrors(['Não há nada para gravar']);

        $this->assertSame(0, EmailTemplate::query()->count());
    }

    public function test_layout_null_goes_back_to_the_blade(): void
    {
        $templates = app(EmailTemplates::class);
        $templates->saveLayered('abandoned_cart', ['subject' => 'Gravado'], 0, null, 'pt', TemplateLayouts::clean('abandoned_cart', self::CART_LAYOUT), true);

        $arguments = ['key' => 'abandoned_cart', 'layout' => null, 'version' => 1];
        ['confirmacao' => $token, 'preview_url' => $url] = $this->ask($arguments);

        // A proposta mostra o Blade, mesmo com o layout gravado.
        $this->browser($this->admin)->get($url)
            ->assertOk()
            ->assertDontSee('Ainda a pensar')
            ->assertSee('Vaso Geométrico');

        $this->confirm($arguments, $token)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('version', 2)->etc());

        $row = EmailTemplate::query()->sole();
        $this->assertSame(['subject' => 'Gravado'], $row->content);
        $this->assertNull($templates->state('abandoned_cart')['layout']);
    }

    public function test_the_first_step_says_what_happens_to_the_layout(): void
    {
        $templates = app(EmailTemplates::class);
        $templates->saveLayered('abandoned_cart', [], 0, null, 'pt', TemplateLayouts::clean('abandoned_cart', self::CART_LAYOUT), true);
        $fields = ['key' => 'abandoned_cart', 'fields' => ['subject' => 'O teu carrinho'], 'version' => 1];

        // Sem `layout`: fica como esta, sem aviso.
        $this->writer()->tool(TemplateSaveTool::class, $fields)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('layout_change', TemplateSaveTool::LAYOUT_KEPT)
                ->where('message', fn (string $message): bool => ! str_contains($message, 'tira o layout'))
                ->etc());

        // Uma lista: substituido, com quantas seccoes.
        $this->writer()->tool(TemplateSaveTool::class, [...$fields, 'layout' => self::CART_LAYOUT])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('layout_change', 'substituído (5 secções)')
                ->etc());

        // `layout: null` (mesmo que venha a mais): removido, e a mensagem diz-o.
        $this->writer()->tool(TemplateSaveTool::class, [...$fields, 'layout' => null])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('layout_change', 'removido — o email volta ao de origem')
                ->where('message', fn (string $message): bool => str_contains($message, 'Atenção: este pedido tira o layout próprio deste email, que volta ao de origem.'))
                ->etc());

        // Null sem nada gravado (noutra lingua) nao tira nada: fica como esta.
        $this->writer()->tool(TemplateSaveTool::class, ['key' => 'abandoned_cart', 'fields' => ['subject' => 'Hi'], 'layout' => null, 'version' => 0, 'locale' => 'en'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('layout_change', TemplateSaveTool::LAYOUT_KEPT)->etc());

        // Nada foi gravado em nenhum dos pedidos.
        $this->assertSame(1, $templates->state('abandoned_cart')['version']);
        $this->assertSame(1, EmailTemplate::query()->count());
    }

    public function test_the_second_step_also_says_what_happened_to_the_layout(): void
    {
        app(EmailTemplates::class)->saveLayered('abandoned_cart', [], 0, null, 'pt', TemplateLayouts::clean('abandoned_cart', self::CART_LAYOUT), true);
        $arguments = ['key' => 'abandoned_cart', 'layout' => null, 'version' => 1];
        $token = $this->ask($arguments)['confirmacao'];

        $this->confirm($arguments, $token)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('layout_change', TemplateSaveTool::LAYOUT_REMOVED)
                ->where('version', 2)
                ->etc());
    }

    public function test_an_empty_layout_is_refused(): void
    {
        $this->writer()->tool(TemplateSaveTool::class, ['key' => 'care_tips', 'layout' => [], 'version' => 0])
            ->assertHasErrors(['O layout não pode ficar vazio. Para voltar ao email de origem, manda layout: null.']);

        // Uma variavel que o template nao tem tambem.
        $this->writer()->tool(TemplateSaveTool::class, [
            'key' => 'care_tips',
            'layout' => [['type' => 'heading', 'text' => 'Olá {{Nome}}'], ['type' => 'intro']],
            'version' => 0,
        ])->assertHasErrors(['layout.0.text: Há chavetas por fechar ou mal escritas.']);

        $this->assertSame(0, EmailTemplate::query()->count());
    }

    public function test_the_layout_argument_says_not_to_send_it_to_keep_the_layout(): void
    {
        $schema = app(TemplateSaveTool::class)->toArray()['inputSchema'];

        $this->assertStringContainsString('Não mandes "layout" se não quiseres mexer no layout; null remove-o', $schema['properties']['layout']['description']);
    }

    public function test_fields_and_layout_together_are_one_version(): void
    {
        $arguments = ['key' => 'abandoned_cart', 'fields' => ['subject' => 'O teu carrinho'], 'layout' => self::CART_LAYOUT, 'version' => 0];
        $token = $this->ask($arguments)['confirmacao'];

        $this->confirm($arguments, $token)->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json->where('version', 1)->etc());

        $state = app(EmailTemplates::class)->state('abandoned_cart');
        $this->assertSame('O teu carrinho', $state['fields']['subject']);
        $this->assertSame('heading', $state['layout'][0]['type'] ?? null);
        $this->assertSame(1, EmailTemplateRevision::query()->count());
    }

    public function test_the_list_marks_the_templates_with_a_layout(): void
    {
        app(EmailTemplates::class)->saveLayered('abandoned_cart', [], 0, null, 'en', TemplateLayouts::clean('abandoned_cart', self::CART_LAYOUT), true);
        app(EmailTemplates::class)->saveLayered('win_back', [], 0, null, 'pt', TemplateLayouts::default('win_back'), true);

        $this->reader()->tool(TemplatesListTool::class)
            ->assertOk()
            ->assertStructuredContent(function (AssertableJson $json): void {
                $templates = collect($json->toArray()['templates'])->keyBy('key');

                $this->assertTrue($templates['win_back']['has_layout']);
                $this->assertSame(['pt'], $templates['win_back']['layout_locales']);
                $this->assertFalse($templates['abandoned_cart']['has_layout']);
                $this->assertSame(['en'], $templates['abandoned_cart']['layout_locales']);
                $this->assertFalse($templates['order_confirmation']['has_layout']);
                $this->assertSame([], $templates['order_confirmation']['layout_locales']);
                // Um layout sem campos nao conta como texto gravado.
                $this->assertSame([], $templates['win_back']['saved_locales']);

                $json->etc();
            });
    }
}
