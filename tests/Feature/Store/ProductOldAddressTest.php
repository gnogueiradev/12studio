<?php

namespace Tests\Feature\Store;

use App\Models\Product;
use App\Models\Variant;
use App\Services\ProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Um produto que muda de endereco leva consigo quem ja o tinha: o Google, um
 * link partilhado, um email antigo. O endereco velho responde 301 para o novo,
 * no mesmo idioma — antes dava 404 e o Search Console listava-o como "Nao
 * encontrado" nos quatro idiomas (a "Personagem Suriel", 2026-12-14).
 */
class ProductOldAddressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Cache::flush();
    }

    public function test_the_old_address_moves_permanently_to_the_new_one_in_every_language(): void
    {
        $product = $this->product('personagem-antigo');

        app(ProductService::class)->update($product, ['slug' => 'figura-nova']);

        $this->get('/produtos/personagem-antigo')->assertStatus(301)->assertRedirect('/produtos/figura-nova');
        $this->get('/en/produtos/personagem-antigo')->assertStatus(301)->assertRedirect('/en/produtos/figura-nova');
        $this->get('/produtos/figura-nova')->assertOk();
    }

    public function test_the_query_string_goes_along(): void
    {
        $product = $this->product('antigo');
        $variant = $product->variants()->first();

        app(ProductService::class)->update($product, ['slug' => 'novo']);

        $this->get('/fr/produtos/antigo?variante='.$variant->id)
            ->assertRedirect('/fr/produtos/novo?variante='.$variant->id);
    }

    public function test_every_old_address_goes_straight_to_the_current_one(): void
    {
        $product = $this->product('primeiro');

        app(ProductService::class)->update($product, ['slug' => 'segundo']);
        app(ProductService::class)->update($product->fresh(), ['slug' => 'terceiro']);

        // Sem cadeias de redirecionamentos: o Google segue poucas.
        $this->get('/produtos/primeiro')->assertRedirect('/produtos/terceiro');
        $this->get('/produtos/segundo')->assertRedirect('/produtos/terceiro');
    }

    public function test_going_back_to_an_old_address_serves_the_page_again(): void
    {
        $product = $this->product('vaso');

        app(ProductService::class)->update($product, ['slug' => 'vaso-novo']);
        app(ProductService::class)->update($product->fresh(), ['slug' => 'vaso']);

        $this->get('/produtos/vaso')->assertOk();
        $this->get('/produtos/vaso-novo')->assertRedirect('/produtos/vaso');
    }

    public function test_a_product_that_takes_an_old_address_keeps_it(): void
    {
        $old = $this->product('caneca');
        app(ProductService::class)->update($old, ['slug' => 'caneca-antiga']);

        $this->product('caneca');

        $this->get('/produtos/caneca')->assertOk();
    }

    public function test_an_old_address_of_a_product_no_longer_for_sale_is_still_a_404(): void
    {
        $product = $this->product('lampada');
        app(ProductService::class)->update($product, ['slug' => 'lampada-nova']);
        $product->fresh()->update(['status' => 'archived']);

        // Redirecionar para uma pagina que da 404 so mudava o erro de sitio.
        $this->get('/produtos/lampada')->assertNotFound();
    }

    public function test_renaming_without_touching_the_address_records_nothing(): void
    {
        $product = $this->product('jarra');

        app(ProductService::class)->update($product, ['name' => 'Jarra Grande']);
        app(ProductService::class)->update($product->fresh(), ['slug' => 'jarra']);

        $this->assertDatabaseCount('product_slug_redirects', 0);
    }

    public function test_the_migration_brings_back_the_address_the_search_console_reported(): void
    {
        $this->product('figura-encapuzada-com-chavena');
        Schema::drop('product_slug_redirects');

        $migration = require database_path('migrations/2026_12_18_000010_create_product_slug_redirects_table.php');
        $migration->up();

        $this->get('/es/produtos/personagem-suriel-com-chavena-de-cafe')
            ->assertStatus(301)
            ->assertRedirect('/es/produtos/figura-encapuzada-com-chavena');
    }

    private function product(string $slug): Product
    {
        $product = Product::factory()->create(['slug' => $slug]);
        Variant::factory()->for($product)->create();

        return $product;
    }
}
