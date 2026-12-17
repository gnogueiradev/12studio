<?php

namespace Tests\Feature\Store;

use App\Models\Category;
use App\Models\Menu;
use App\Models\User;
use App\PageBuilder\Pages;
use App\Services\BrandSettings;
use App\Services\SettingService;
use App\Services\StoreMenus;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * O que o StoreLayout recebe em todas as paginas da montra: menus ja no
 * idioma da pagina, contactos e redes preenchidos, categorias do rodape.
 */
class StorefrontTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
    }

    public function test_the_default_header_is_translated_and_localized(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('storefront.menus.header', 4)
            ->where('storefront.menus.header.0', [
                'label' => 'Catálogo',
                'href' => '/produtos',
                'external' => false,
                'children' => [],
            ]));

        $this->get('/en')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.menus.header.0.label', 'Shop')
            ->where('storefront.menus.header.0.href', '/en/produtos'));
    }

    public function test_a_page_without_its_own_description_uses_the_brand_tagline(): void
    {
        $tagline = app(BrandSettings::class)->tagline();
        $this->assertNotSame('', $tagline);
        app(Pages::class)->system('about');

        $this->get('/sobre')->assertSee('<meta name="description" content="'.e($tagline).'">', false);
    }

    /**
     * A frase da marca escreve-se so em portugues: noutro idioma, a descricao
     * por omissao e a da loja nesse idioma. Uma pagina francesa com a meta
     * description em portugues e das que o Google rastreia e nao indexa.
     */
    public function test_in_other_languages_a_page_without_its_own_description_uses_the_translated_one(): void
    {
        app(Pages::class)->system('contact');
        $tagline = app(BrandSettings::class)->tagline();

        foreach (['es', 'en', 'fr'] as $locale) {
            $expected = (string) trans('seo.home_description', [], $locale);
            $this->assertNotSame($tagline, $expected);

            $this->get("/{$locale}/contacto")
                ->assertSee('<meta name="description" content="'.e($expected).'">', false);
        }
    }

    /**
     * A pagina inicial nasce sem titulo SEO: em vez de so o nome da marca,
     * uma frase sobre o que a loja vende, ate o dono escrever a sua.
     */
    public function test_the_home_page_has_a_descriptive_title_and_description_by_default(): void
    {
        $html = $this->get('/')
            ->assertInertia(fn (Assert $page) => $page->where('page.title', 'Peças impressas em 3D, feitas em Portugal'))
            ->getContent();

        $this->assertStringContainsString('<meta property="og:title" content="Peças impressas em 3D, feitas em Portugal - ', $html);
        $this->assertStringContainsString('<meta name="description" content="Peças impressas em 3D, feitas em Portugal: decoração', $html);
        $this->assertStringContainsString('"@type":"OnlineStore"', $html);
        $this->assertStringContainsString('"@type":"WebSite"', $html);

        $this->get('/en')->assertInertia(fn (Assert $page) => $page->where('page.title', '3D printed pieces, made in Portugal'));
    }

    public function test_the_home_page_keeps_the_title_the_owner_wrote(): void
    {
        $home = app(Pages::class)->system('home');
        $home->forceFill(['seo' => ['pt' => ['title' => 'Vasos e candeeiros 3D', 'description' => 'A nossa frase.']]])->save();

        $this->get('/')
            ->assertInertia(fn (Assert $page) => $page->where('page.title', 'Vasos e candeeiros 3D'))
            ->assertSee('<meta name="description" content="A nossa frase.">', false);
    }

    public function test_the_portuguese_home_seo_never_leaks_into_other_languages(): void
    {
        $home = app(Pages::class)->system('home');
        $home->forceFill(['seo' => ['pt' => ['title' => 'Vasos e candeeiros 3D', 'description' => 'A nossa frase.']]])->save();

        $html = $this->get('/en')
            ->assertInertia(fn (Assert $page) => $page->where('page.title', '3D printed pieces, made in Portugal'))
            ->getContent();

        $this->assertStringNotContainsString('A nossa frase.', $html);
        $this->assertStringContainsString('<meta name="description" content="'.e((string) trans('seo.home_description', [], 'en')).'">', $html);
    }

    public function test_the_default_footer_links_the_complaints_book(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('storefront.menus.footer', 2)
            ->where('storefront.menus.footer.1.label', 'Legal')
            ->where('storefront.menus.footer.1.children.2', [
                'label' => 'Livro de Reclamações',
                'href' => StoreMenus::COMPLAINTS_BOOK_URL,
                'external' => true,
                'children' => [],
            ]));
    }

    public function test_a_saved_menu_replaces_the_default_and_drops_broken_items(): void
    {
        Menu::query()->create(['location' => 'header', 'items' => [
            ['label' => ['pt' => 'Natal', 'en' => 'Christmas'], 'type' => 'path', 'target' => '/natal'],
            ['label' => ['pt' => 'Só em PT'], 'type' => 'path', 'target' => '/sobre'],
            ['label' => ['pt' => 'Etsy'], 'type' => 'url', 'target' => 'https://www.etsy.com/shop/x'],
            ['label' => ['pt' => 'Email'], 'type' => 'email', 'target' => 'ola@loja.pt'],
            ['label' => ['pt' => 'Mau'], 'type' => 'url', 'target' => 'javascript:alert(1)'],
            ['label' => ['pt' => 'Outro site'], 'type' => 'path', 'target' => '//evil.example'],
            ['label' => ['pt' => 'Outro site'], 'type' => 'path', 'target' => '/\\evil.example'],
            ['label' => ['pt' => ''], 'type' => 'path', 'target' => '/vazio'],
            'lixo',
        ]]);

        $this->get('/en')->assertInertia(fn (Assert $page) => $page
            ->has('storefront.menus.header', 4)
            ->where('storefront.menus.header.0.label', 'Christmas')
            ->where('storefront.menus.header.0.href', '/en/natal')
            // Sem rotulo em ingles, fica o portugues.
            ->where('storefront.menus.header.1.label', 'Só em PT')
            ->where('storefront.menus.header.2.external', true)
            ->where('storefront.menus.header.3.href', 'mailto:ola@loja.pt'));
    }

    public function test_only_filled_contacts_and_networks_are_shared(): void
    {
        $settings = app(SettingService::class);
        $settings->set(StoreSettings::KEY_CONTACT_EMAIL, 'ola@loja.pt');
        $settings->set(StoreSettings::KEY_RESPONSE_HOURS, 24);
        $settings->set(StoreSettings::KEY_SOCIAL, ['instagram' => 'https://instagram.com/loja', 'tiktok' => '']);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.contact', ['email' => 'ola@loja.pt', 'responseHours' => 24])
            ->where('storefront.social', [
                ['network' => 'instagram', 'label' => 'Instagram', 'url' => 'https://instagram.com/loja'],
            ]));
    }

    public function test_there_is_no_announcement_until_one_is_enabled(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.announcement', null));

        app(SettingService::class)->set(StoreSettings::KEY_ANNOUNCEMENT, [
            'enabled' => false,
            'text' => ['pt' => 'Portes grátis acima de 25 €'],
            'link' => '',
        ]);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.announcement', null));
    }

    public function test_the_announcement_comes_in_the_page_language_with_a_localized_link(): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_ANNOUNCEMENT, [
            'enabled' => true,
            'text' => ['pt' => 'Portes grátis acima de 25 €', 'es' => '', 'en' => 'Free shipping over €25', 'fr' => ''],
            'link' => '/envios-e-devolucoes',
        ]);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.announcement', [
                'text' => 'Portes grátis acima de 25 €',
                'href' => '/envios-e-devolucoes',
                'external' => false,
            ]));

        $this->get('/en')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.announcement.text', 'Free shipping over €25')
            ->where('storefront.announcement.href', '/en/envios-e-devolucoes'));

        // Sem texto em espanhol, vai o portugues.
        $this->get('/es')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.announcement.text', 'Portes grátis acima de 25 €'));
    }

    public function test_an_external_announcement_link_is_kept_as_is(): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_ANNOUNCEMENT, [
            'enabled' => true,
            'text' => ['pt' => 'Também na Etsy'],
            'link' => 'https://www.etsy.com/shop/Oficina',
        ]);

        $this->get('/fr')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.announcement', [
                'text' => 'Também na Etsy',
                'href' => 'https://www.etsy.com/shop/Oficina',
                'external' => true,
            ]));
    }

    public function test_the_footer_lists_only_visible_categories(): void
    {
        Category::factory()->create(['name' => 'Vasos', 'slug' => 'vasos', 'status' => 'visible', 'sort_order' => 2]);
        Category::factory()->create(['name' => 'Candeeiros', 'slug' => 'candeeiros', 'status' => 'visible', 'sort_order' => 1]);
        Category::factory()->create(['name' => 'Escondida', 'slug' => 'escondida', 'status' => 'hidden']);
        Category::factory()->create(['name' => 'Arquivada', 'slug' => 'arquivada', 'status' => 'archived']);

        $this->get('/fr')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.categories', [
                ['label' => 'Candeeiros', 'href' => '/fr/categoria/candeeiros'],
                ['label' => 'Vasos', 'href' => '/fr/categoria/vasos'],
            ]));
    }

    public function test_the_backoffice_does_not_get_the_storefront(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->missing('storefront'));
    }
}
