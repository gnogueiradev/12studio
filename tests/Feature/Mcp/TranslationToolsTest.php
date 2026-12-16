<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\PageGetTool;
use App\Mcp\Tools\Read\PagesListTool;
use App\Mcp\Tools\Read\TranslationsMissingTool;
use App\Mcp\Tools\Write\Catalog\ColorUpdateTool;
use App\Mcp\Tools\Write\Catalog\MaterialUpdateTool;
use App\Mcp\Tools\Write\Translations\CategoryTranslationSetTool;
use App\Mcp\Tools\Write\Translations\PageContentTranslateTool;
use App\Mcp\Tools\Write\Translations\ProductTranslationSetTool;
use App\Models\Category;
use App\Models\Color;
use App\Models\Material;
use App\Models\Product;
use App\Models\User;
use App\PageBuilder\PageBuilderService;
use App\PageBuilder\PageDocument;
use App\Services\TranslationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * "Claude, traduz o catalogo e a landing do Natal para ES, EN e FR": as
 * ferramentas que o tornam possivel.
 */
class TranslationToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function reader(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read']);

        return StudioServer::actingAs($this->admin);
    }

    private function writer(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($this->admin);
    }

    public function test_product_translation_set_saves_and_sanitizes(): void
    {
        $product = Product::factory()->create(['name' => 'Vaso Onda', 'personalization_fields' => [['key' => 'nome', 'label' => 'Nome']]]);

        $this->writer()->tool(ProductTranslationSetTool::class, [
            'id' => $product->id,
            'locale' => 'en',
            'name' => 'Wave Vase',
            'description' => '<p>A vase.</p><script>x</script>',
            'personalization_labels' => ['nome' => 'Name'],
        ])->assertOk()->assertSee('Wave Vase');

        $translation = $product->translations()->where('locale', 'en')->sole();
        $this->assertSame('Wave Vase', $translation->name);
        $this->assertStringNotContainsString('script', (string) $translation->description);
        $this->assertSame('Name', $product->fresh()->personalization_fields[0]['label_i18n']['en']);
    }

    public function test_it_translates_choice_options_via_mcp(): void
    {
        $product = Product::factory()->create(['personalization_fields' => [[
            'key' => 'letra', 'label' => 'Letra', 'type' => 'choice',
            'options' => [['value' => 'Redonda', 'label_i18n' => ['fr' => 'Ronde']], ['value' => 'Cursiva']],
        ]]]);

        $this->writer()->tool(ProductTranslationSetTool::class, [
            'id' => $product->id,
            'locale' => 'en',
            'personalization_option_labels' => ['letra' => ['Redonda' => 'Rounded', 'Cursiva' => 'Script', 'Inexistente' => 'X']],
        ])->assertOk();

        $options = $product->fresh()->personalization_fields[0]['options'];
        $this->assertSame('Rounded', $options[0]['label_i18n']['en']);
        $this->assertSame('Ronde', $options[0]['label_i18n']['fr']);
        $this->assertSame('Script', $options[1]['label_i18n']['en']);

        $this->writer()->tool(ProductTranslationSetTool::class, [
            'id' => $product->id,
            'locale' => 'en',
            'personalization_option_labels' => ['letra' => ['Redonda' => '']],
        ])->assertOk();

        $options = $product->fresh()->personalization_fields[0]['options'];
        $this->assertArrayNotHasKey('en', $options[0]['label_i18n']);
        $this->assertSame('Ronde', $options[0]['label_i18n']['fr']);
        $this->assertSame('Script', $options[1]['label_i18n']['en']);
    }

    public function test_the_default_language_and_unknown_languages_are_refused(): void
    {
        $product = Product::factory()->create();

        $this->writer()->tool(ProductTranslationSetTool::class, ['id' => $product->id, 'locale' => 'pt', 'name' => 'X'])->assertHasErrors();
        $this->writer()->tool(ProductTranslationSetTool::class, ['id' => $product->id, 'locale' => 'de', 'name' => 'X'])->assertHasErrors();
        $this->assertSame(0, $product->translations()->count());
    }

    public function test_translation_writes_need_a_write_key(): void
    {
        $this->reader()->tool(ProductTranslationSetTool::class, ['id' => 1, 'locale' => 'en'])->assertNotRegistered();
    }

    public function test_category_translation_set(): void
    {
        $category = Category::factory()->create(['name' => 'Vasos']);

        $this->writer()->tool(CategoryTranslationSetTool::class, ['id' => $category->id, 'locale' => 'fr', 'name' => 'Pots'])->assertOk();

        $this->assertSame('Pots', $category->translations()->where('locale', 'fr')->sole()->name);
    }

    public function test_translations_missing_lists_missing_and_outdated(): void
    {
        $done = Product::factory()->create(['name' => 'Feito']);
        $old = Product::factory()->create(['name' => 'Antigo']);
        Product::factory()->create(['name' => 'Por traduzir']);
        Product::factory()->create(['name' => 'Rascunho', 'status' => 'draft']);
        $service = app(TranslationService::class);

        foreach (['es', 'en', 'fr'] as $locale) {
            $service->setProduct($done, $locale, ['name' => "Feito {$locale}"]);
            $service->setProduct($old, $locale, ['name' => "Antigo {$locale}"]);
        }
        $old->update(['name' => 'Antigo mudado']);

        $this->reader()->tool(TranslationsMissingTool::class, ['type' => 'products'])
            ->assertOk()
            ->assertSee('Por traduzir')
            ->assertSee('Antigo mudado')
            ->assertSee('outdated')
            ->assertDontSee('Feito');
    }

    public function test_pages_can_be_read_and_translated(): void
    {
        $service = app(PageBuilderService::class);
        $page = $service->createLanding(['name' => 'Natal', 'slug' => 'natal']);
        $service->saveDraft($page, [['id' => 'b1', 'type' => 'banner', 'content' => ['pt' => ['title' => 'Feliz Natal', 'text' => 'Encomenda já']]]]);

        $this->reader()->tool(PagesListTool::class)->assertOk()->assertSee('natal');
        $this->reader()->tool(PageGetTool::class, ['id' => $page->id])->assertOk()->assertSee('Feliz Natal')->assertSee('b1');

        $this->writer()->tool(PageContentTranslateTool::class, [
            'id' => $page->id,
            'locale' => 'en',
            'blocks' => [['id' => 'b1', 'content' => ['title' => 'Merry Christmas', 'text' => 'Order now']]],
        ])->assertOk();

        $page->refresh();
        $this->assertSame('Merry Christmas', $page->draft_blocks[0]['children'][0]['content']['en']['title']);
        $this->assertSame('Feliz Natal', $page->draft_blocks[0]['children'][0]['content']['pt']['title']);
        // Traduzir grava o rascunho; o site so muda quando se publica.
        $this->assertNull($page->published_blocks);

        $this->writer()->tool(PageContentTranslateTool::class, [
            'id' => $page->id,
            'locale' => 'en',
            'blocks' => [['id' => 'nao-existe', 'content' => ['title' => 'X']]],
        ])->assertHasErrors();
    }

    public function test_the_portuguese_of_a_page_can_be_written_to_the_draft(): void
    {
        // Os textos legais vieram escritos de fora: colar 3 paginas a mao no
        // editor era o unico caminho. O portugues de uma pagina grava-se como
        // as traducoes, so no rascunho; publicar continua a ser do dono.
        $service = app(PageBuilderService::class);
        $page = $service->createLanding(['name' => 'Natal', 'slug' => 'natal']);
        $service->saveDraft($page, [['id' => 'b1', 'type' => 'banner', 'content' => ['pt' => ['title' => 'Feliz Natal', 'text' => 'Encomenda já'], 'en' => ['title' => 'Merry Christmas']]]]);

        $this->writer()->tool(PageContentTranslateTool::class, [
            'id' => $page->id,
            'locale' => 'pt',
            'blocks' => [['id' => 'b1', 'content' => ['title' => 'Bom Natal']]],
        ])->assertOk();

        $page->refresh();
        $content = $page->draft_blocks[0]['children'][0]['content'];
        $this->assertSame('Bom Natal', $content['pt']['title']);
        // Os campos que nao vieram ficam como estavam, e os outros idiomas tambem.
        $this->assertSame('Encomenda já', $content['pt']['text']);
        $this->assertSame('Merry Christmas', $content['en']['title']);
        $this->assertNull($page->published_blocks);

        $this->writer()->tool(PageContentTranslateTool::class, [
            'id' => $page->id,
            'locale' => 'de',
            'blocks' => [['id' => 'b1', 'content' => ['title' => 'Frohe Weihnachten']]],
        ])->assertHasErrors();
    }

    public function test_translate_page_finds_nested_nodes(): void
    {
        $service = app(PageBuilderService::class);
        $page = $service->createLanding(['name' => 'Natal', 'slug' => 'natal']);
        $service->saveDraft($page, [[
            'id' => 'sec',
            'type' => 'container',
            'style' => ['direction' => ['desktop' => 'row']],
            'children' => [
                ['id' => 'col', 'type' => 'container', 'children' => [
                    ['id' => 'fundo', 'type' => 'banner', 'content' => ['pt' => ['title' => 'Feliz Natal']]],
                ]],
            ],
        ]]);

        $this->assertSame(['en', 'es', 'fr'], collect(app(TranslationService::class)->pageMissingLocales($page->refresh()))->sort()->values()->all());

        $this->writer()->tool(PageContentTranslateTool::class, [
            'id' => $page->id,
            'locale' => 'en',
            'blocks' => [['id' => 'fundo', 'content' => ['title' => 'Merry Christmas']]],
        ])->assertOk();

        $node = PageDocument::find($page->refresh()->draft_blocks, 'fundo');
        $this->assertSame('Merry Christmas', $node['content']['en']['title']);
        $this->assertSame('Feliz Natal', $node['content']['pt']['title']);
        $this->assertSame('col', $page->draft_blocks[0]['children'][0]['id']);
    }

    public function test_mcp_page_get_returns_the_tree(): void
    {
        $service = app(PageBuilderService::class);
        $page = $service->createLanding(['name' => 'Natal', 'slug' => 'natal']);
        $service->saveDraft($page, [[
            'id' => 'sec',
            'type' => 'container',
            'children' => [
                ['id' => 'col', 'type' => 'container', 'children' => [
                    ['id' => 'fundo', 'type' => 'banner', 'content' => ['pt' => ['title' => 'Feliz Natal']]],
                ]],
            ],
        ]]);

        $this->reader()->tool(PageGetTool::class, ['id' => $page->id])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('format', 'v2')
                ->where('blocks.0.id', 'sec')
                ->where('blocks.0.type', 'container')
                ->where('blocks.0.children.0.id', 'col')
                ->where('blocks.0.children.0.children.0.id', 'fundo')
                ->where('blocks.0.children.0.children.0.type', 'banner')
                ->where('blocks.0.children.0.children.0.fields.0.key', 'title')
                ->where('blocks.0.children.0.children.0.fields.0.values.pt', 'Feliz Natal')
                ->etc());

        $this->reader()->tool(PagesListTool::class)
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('pages', fn ($pages) => collect($pages)->firstWhere('key', null)['blocks'] === 1
                    && collect($pages)->firstWhere('key', null)['format'] === 'v2'));
    }

    public function test_a_container_id_is_refused_when_translating(): void
    {
        $service = app(PageBuilderService::class);
        $page = $service->createLanding(['name' => 'Natal', 'slug' => 'natal']);
        $service->saveDraft($page, [['id' => 'sec', 'type' => 'container', 'children' => [
            ['id' => 'b1', 'type' => 'banner', 'content' => ['pt' => ['title' => 'Feliz Natal']]],
        ]]]);

        try {
            app(TranslationService::class)->translatePage($page, 'en', [['id' => 'sec', 'content' => ['title' => 'X']]]);
            $this->fail('Um contentor nao tem texto para traduzir.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('contentor', $exception->errors()['blocks.0.id'][0]);
        }

        $this->assertSame([], PageDocument::find($page->refresh()->draft_blocks, 'sec')['content']);
    }

    public function test_colour_and_material_names_are_translated_through_their_update_tools(): void
    {
        $color = Color::factory()->create(['name' => 'Azul']);
        $material = Material::factory()->create(['name' => 'Madeira']);

        $this->writer()->tool(ColorUpdateTool::class, ['id' => $color->id, 'name_i18n' => ['en' => 'Blue', 'fr' => 'Bleu']])->assertOk();
        $this->writer()->tool(MaterialUpdateTool::class, ['id' => $material->id, 'name_i18n' => ['es' => 'Madera']])->assertOk();

        $this->assertSame(['en' => 'Blue', 'fr' => 'Bleu'], $color->fresh()->name_i18n);
        $this->assertSame(['es' => 'Madera'], $material->fresh()->name_i18n);
    }

    public function test_translations_missing_includes_pages(): void
    {
        $service = app(PageBuilderService::class);
        $page = $service->createLanding(['name' => 'Natal', 'slug' => 'natal']);
        $service->saveDraft($page, [['type' => 'banner', 'content' => ['pt' => ['title' => 'Feliz Natal']]]]);

        $this->reader()->tool(TranslationsMissingTool::class, ['type' => 'pages'])->assertOk()->assertSee('Natal');
    }
}
