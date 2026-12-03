<?php

namespace Tests\Feature\Newsletter;

use App\Models\Media;
use App\Models\Newsletter;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\PromoCode;
use App\Models\Variant;
use App\Newsletter\NewsletterRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\TestCase;

/**
 * O instantaneo das newsletters: as oito seccoes, em pt e en, html e texto,
 * tal como as campanhas as renderizam. Quem mexer no renderizador de seccoes
 * tem de deixar isto igual, byte a byte.
 *
 * Grava-se so o que falta (o ComparesMailFixtures nunca regrava); para
 * regravar um, apaga-se primeiro, a mao.
 */
class NewsletterRendererGoldenTest extends TestCase
{
    use ComparesMailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
        $this->fixMailEnvironment();
    }

    private function newsletter(): Newsletter
    {
        $vase = Product::factory()->create(['name' => 'Vaso Onda', 'slug' => 'vaso-onda', 'description' => null]);
        Variant::factory()->for($vase)->isDefault()->create(['sku' => 'VASO-1', 'price_cents' => 1290]);
        Variant::factory()->for($vase)->create(['sku' => 'VASO-2', 'price_cents' => 1890]);
        ProductImage::factory()->for($vase)->primary()->create(['path' => 'products/vaso-onda.jpg']);

        $lamp = Product::factory()->create(['name' => 'Candeeiro Lua', 'slug' => 'candeeiro-lua', 'description' => null]);
        Variant::factory()->for($lamp)->isDefault()->create(['sku' => 'LUA-1', 'price_cents' => 3450]);

        $third = Product::factory()->create(['name' => 'Porta-chaves Sol', 'slug' => 'porta-chaves-sol', 'description' => null]);
        Variant::factory()->for($third)->isDefault()->create(['sku' => 'SOL-1', 'price_cents' => 650]);

        $banner = Media::factory()->create(['path' => 'media/banner.jpg']);
        $column = Media::factory()->create(['path' => 'media/coluna.jpg']);

        PromoCode::factory()->create([
            'code' => 'NATAL10',
            'expires_at' => CarbonImmutable::parse('2026-12-31 23:59:59'),
        ]);

        return Newsletter::factory()->create([
            'subject' => 'Novidades de dezembro',
            'preheader' => 'Há um código e novidades',
            'sections' => [
                ['type' => 'heading', 'text' => 'Novidades & prendas'],
                ['type' => 'text', 'html' => "<p>Olá, <strong>amigos</strong>.</p>\n\n<ul><li>Peças novas</li><li>Ver <a href=\"/produtos/vaso-onda\">o vaso</a></li></ul>"],
                ['type' => 'image', 'media_id' => $banner->id, 'alt' => 'Montra de Natal'],
                ['type' => 'button', 'label' => 'Ver a loja', 'url' => '/produtos'],
                ['type' => 'products', 'product_ids' => [$vase->id, $lamp->id, $third->id]],
                ['type' => 'coupon', 'code' => 'NATAL10', 'text' => "10% em tudo\nAté ao fim do mês"],
                ['type' => 'divider'],
                ['type' => 'columns', 'columns' => [
                    ['media_id' => $column->id, 'alt' => 'Um vaso', 'title' => 'Vasos', 'text' => "Feitos **à mão**.\nUm a um.", 'button_label' => 'Ver vasos', 'button_url' => '/produtos'],
                    ['title' => 'Copos & taças', 'text' => 'Sopro de vidro.'],
                ]],
            ],
        ]);
    }

    public function test_every_section_type_renders_byte_identical(): void
    {
        $newsletter = $this->newsletter();

        foreach (['pt', 'en'] as $locale) {
            $rendered = app(NewsletterRenderer::class)->render($newsletter, $locale);

            foreach (['html' => 'html', 'text' => 'txt'] as $part => $extension) {
                $path = base_path("tests/Feature/Newsletter/fixtures/golden-{$locale}.{$extension}");
                $contents = $this->withoutYear($rendered[$part]);

                if (! is_file($path)) {
                    file_put_contents($path, $contents);
                }

                $this->assertSame(file_get_contents($path), $contents, "O {$part} em {$locale} mudou.");
            }
        }
    }
}
