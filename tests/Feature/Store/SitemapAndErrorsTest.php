<?php

namespace Tests\Feature\Store;

use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\PageBuilder\Pages;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SitemapAndErrorsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Cache::flush();
    }

    public function test_the_sitemap_lists_what_is_public_in_every_language(): void
    {
        $product = Product::factory()->create(['slug' => 'vaso']);
        Variant::factory()->for($product)->create();
        Product::factory()->create(['slug' => 'rascunho', 'status' => 'draft']);
        app(Pages::class)->system('home');
        app(Pages::class)->system('about');
        app(Pages::class)->system('terms');

        $xml = $this->get('/sitemap.xml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->getContent();

        $this->assertStringContainsString('<loc>'.url('/produtos/vaso').'</loc>', $xml);
        $this->assertStringContainsString('<loc>'.url('/en/produtos/vaso').'</loc>', $xml);
        $this->assertStringContainsString('<loc>'.url('/sobre').'</loc>', $xml);
        $this->assertStringContainsString('hreflang="fr" href="'.url('/fr/sobre').'"', $xml);
        $this->assertStringNotContainsString('rascunho', $xml);
        // As legais nascem em rascunho.
        $this->assertStringNotContainsString('/termos', $xml);
    }

    public function test_switched_off_languages_stay_out_of_the_sitemap(): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);
        app(Pages::class)->system('about');

        $xml = $this->get('/sitemap.xml')->getContent();

        $this->assertStringContainsString(url('/en/sobre'), $xml);
        $this->assertStringNotContainsString(url('/fr/sobre'), $xml);
    }

    public function test_each_address_carries_its_date_and_the_x_default(): void
    {
        $this->travelTo('2026-12-01 10:00:00');
        $product = Product::factory()->create(['slug' => 'vaso']);
        Variant::factory()->for($product)->create();
        $this->travelBack();

        $xml = $this->get('/sitemap.xml')->getContent();

        // As datas da app sao CarbonImmutable: o <lastmod> faltava em todos
        // os enderecos (verificacao de 2026-12-11).
        $this->assertMatchesRegularExpression(
            '#<loc>'.preg_quote(url('/en/produtos/vaso'), '#').'</loc><lastmod>2026-12-01T10:00:00[^<]*</lastmod>#',
            $xml,
        );
        $this->assertStringContainsString('hreflang="x-default" href="'.url('/produtos/vaso').'"', $xml);
        $this->assertNotFalse(simplexml_load_string($xml), 'O sitemap tem de ser XML valido.');
    }

    public function test_a_closed_store_lists_only_its_home_page(): void
    {
        config(['access.store_open' => false]);
        $product = Product::factory()->create(['slug' => 'vaso']);
        Variant::factory()->for($product)->create();
        app(Pages::class)->system('about');

        // A "em breve" e publica em todos os idiomas, e so ela: o Search
        // Console pode ficar ligado antes do lancamento.
        $xml = $this->get('/sitemap.xml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->getContent();

        $this->assertStringContainsString('<loc>'.url('/').'</loc>', $xml);
        $this->assertStringContainsString('<loc>'.url('/en').'</loc>', $xml);
        $this->assertStringNotContainsString('/produtos', $xml);
        $this->assertStringNotContainsString('/sobre', $xml);
        $this->assertSame(count(app(StoreSettings::class)->locales()), substr_count($xml, '<url>'));
    }

    public function test_opening_the_store_fills_the_sitemap_without_waiting_for_the_cache(): void
    {
        config(['access.store_open' => false]);
        $product = Product::factory()->create(['slug' => 'vaso']);
        Variant::factory()->for($product)->create();

        $this->assertStringNotContainsString('/produtos/vaso', $this->get('/sitemap.xml')->getContent());

        app(SettingService::class)->set(StoreSettings::KEY_OPEN, true);

        $this->assertStringContainsString(url('/produtos/vaso'), $this->get('/sitemap.xml')->getContent());
    }

    public function test_store_404s_use_the_store_layout_in_the_right_language(): void
    {
        $this->get('/produtos/nao-existe')->assertNotFound()->assertInertia(fn (Assert $page) => $page
            ->component('store/error')
            ->where('status', 404)
            ->where('locale.current', 'pt')
            ->has('storefront.menus.header'));

        $this->get('/en/nada/aqui')->assertNotFound()->assertInertia(fn (Assert $page) => $page
            ->component('store/error')
            ->where('locale.current', 'en'));
    }

    public function test_an_expired_page_and_too_many_requests_use_the_store_layout_too(): void
    {
        // A pagina crua do Laravel e em ingles ("Page Expired"): quem deixa o
        // /finalizar aberto mais do que a sessao, ou bate num limite, ficava
        // com ela (verificacao de 2026-11-30).
        Route::middleware('web')->get('/teste-erro/{status}', fn (int $status) => abort($status));

        foreach ([419, 429] as $status) {
            $this->get("/teste-erro/{$status}")->assertStatus($status)->assertInertia(fn (Assert $page) => $page
                ->component('store/error')
                ->where('status', $status)
                ->where('locale.current', 'pt'));
        }

        $this->assertSame('A página expirou', trans('store.error.title_419', [], 'pt'));
    }

    public function test_a_form_sent_by_inertia_keeps_its_page_on_419_and_429(): void
    {
        // Um envio a meio do /finalizar nao pode trocar a pagina pela de
        // erro: o formulario perdia-se e o URL ficava o do POST. O layout da
        // montra mostra um aviso traduzido (httpException) e o formulario
        // fica como estava.
        Route::middleware('web')->post('/teste-erro/{status}', fn (int $status) => abort($status));

        foreach ([419, 429] as $status) {
            $response = $this->post("/teste-erro/{$status}", [], ['X-Inertia' => 'true']);

            $response->assertStatus($status);
            $this->assertFalse($response->headers->has('X-Inertia'));
            $response->assertDontSee('store/error');
        }
    }

    public function test_backoffice_and_json_errors_are_left_alone(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/admin/nao-existe')->assertNotFound()->assertDontSee('store/error');
        $this->getJson('/produtos/nao-existe')->assertNotFound()->assertJsonMissing(['component' => 'store/error']);
    }

    public function test_a_closed_store_keeps_the_plain_404(): void
    {
        config(['access.store_open' => false]);

        $this->get('/qualquer/coisa')->assertNotFound()->assertDontSee('store/error');
    }
}
