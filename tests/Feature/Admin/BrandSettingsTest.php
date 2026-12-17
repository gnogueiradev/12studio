<?php

namespace Tests\Feature\Admin;

use App\Mail\OrderShippedMail;
use App\Mail\StaffAccountChangedMail;
use App\Models\Media;
use App\Models\Order;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\BrandSettings;
use App\Services\SettingService;
use App\Services\ThemeSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

/**
 * O nome da loja vive nas definicoes e nao no codigo: a mesma instalacao vai
 * servir mais do que uma loja, e cada uma tem de aparecer com o seu nome.
 */
class BrandSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function rename(string $name, string $tagline = ''): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->patch(route('admin.definicoes.marca'), ['name' => $name, 'tagline' => $tagline])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.definicoes.index'));
    }

    public function test_markup_in_the_name_is_refused_but_an_ampersand_is_fine(): void
    {
        // O nome ia cru para o <title> de todas as paginas: um admin com
        // "</title><plaintext>" deixava a loja e o backoffice em branco
        // (2.a ronda de seguranca de 2026-12-10).
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patch(route('admin.definicoes.marca'), ['name' => '</title><plaintext>', 'tagline' => ''])
            ->assertSessionHasErrors('name');
        $this->actingAs($admin)
            ->patch(route('admin.definicoes.marca'), ['name' => 'Loja', 'tagline' => '<b>frase</b>'])
            ->assertSessionHasErrors('tagline');

        $this->rename('Twelve & Co');
        $this->assertSame('Twelve & Co', app(BrandSettings::class)->name());
    }

    public function test_without_settings_the_name_comes_from_the_config(): void
    {
        config(['shop.name' => 'Loja de Omissao', 'shop.tagline' => 'feito à mão']);

        $brand = app(BrandSettings::class);

        $this->assertSame('Loja de Omissao', $brand->name());
        $this->assertSame('feito à mão', $brand->tagline());
    }

    public function test_every_page_gets_the_brand_as_a_shared_prop(): void
    {
        $this->rename('Oficina do Rui', 'peças em PETG');

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('brand.name', 'Oficina do Rui')
            ->where('brand.tagline', 'peças em PETG')
            ->missing('name'));
    }

    public function test_shared_brand_has_no_logo_by_default(): void
    {
        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('brand.logo', null));
    }

    public function test_shared_brand_carries_the_theme_logo_url(): void
    {
        $media = Media::factory()->create(['path' => 'media/x.png', 'mime' => 'image/png']);
        app(SettingService::class)->set(ThemeSettings::KEY, ['logo' => $media->id]);

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('brand.logo', '/storage/media/x.png'));
    }

    public function test_storefront_logo_carries_the_reduced_versions(): void
    {
        // O cabecalho da montra mostra o logotipo com 32px de altura: vai o
        // srcset das versoes WebP, nao so o original (o de producao tinha
        // 477 KB, o maior ficheiro da pagina inicial no PageSpeed).
        $media = Media::factory()->create([
            'path' => 'media/x.png',
            'mime' => 'image/png',
            'width' => 2172,
            'height' => 724,
            'variants' => ['webp' => [320 => 'media/variants/x-320.webp', 640 => 'media/variants/x-640.webp'], 'og' => 'media/variants/x-og.jpg'],
        ]);
        app(SettingService::class)->set(ThemeSettings::KEY, ['logo' => $media->id]);
        config(['access.store_open' => true]);

        $this->get('/entrar')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.logo.src', '/storage/media/x.png')
            ->where('storefront.logo.srcset', '/storage/media/variants/x-320.webp 320w, /storage/media/variants/x-640.webp 640w')
            ->where('storefront.logo.width', 2172)
            ->where('storefront.logo.height', 724)
            ->etc());
    }

    public function test_storefront_logo_is_null_without_one(): void
    {
        config(['access.store_open' => true]);

        $this->get('/entrar')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.logo', null)
            ->etc());
    }

    public function test_shared_brand_logo_is_null_when_its_media_is_gone(): void
    {
        app(SettingService::class)->set(ThemeSettings::KEY, ['logo' => 999]);

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('brand.logo', null));
    }

    public function test_owner_sets_the_logo_from_settings(): void
    {
        $media = Media::factory()->create();

        $this->actingAs(User::factory()->owner()->create())
            ->patch(route('admin.definicoes.logotipo'), ['logo' => $media->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.definicoes.index'));

        $theme = app(ThemeSettings::class);
        $this->assertSame($media->id, $theme->values()['logo']);
        // So o logotipo: o tema continua o de origem, e a montra nao passa a
        // levar um <style> com as cores de sempre fixadas.
        $this->assertSame(ThemeSettings::DEFAULTS['light'], $theme->values()['light']);
        $this->assertFalse($theme->isCustom());
        $this->assertSame(['logo' => $media->id], app(SettingService::class)->get(ThemeSettings::KEY));
    }

    public function test_logo_from_settings_keeps_the_saved_theme(): void
    {
        app(SettingService::class)->set(ThemeSettings::KEY, ['light' => ['primary' => '#112233'], 'favicon' => 7]);
        $media = Media::factory()->create();

        $this->actingAs(User::factory()->owner()->create())
            ->patch(route('admin.definicoes.logotipo'), ['logo' => $media->id])
            ->assertSessionHasNoErrors();

        $values = app(ThemeSettings::class)->values();
        $this->assertSame('#112233', $values['light']['primary']);
        $this->assertSame(7, $values['favicon']);
        $this->assertSame($media->id, $values['logo']);
    }

    public function test_admin_who_is_not_owner_cannot_set_the_logo(): void
    {
        $admin = User::factory()->admin()->create();
        $media = Media::factory()->create();

        $this->actingAs($admin)
            ->patch(route('admin.definicoes.logotipo'), ['logo' => $media->id])
            ->assertForbidden();

        $this->assertNull(app(ThemeSettings::class)->values()['logo']);

        $this->actingAs($admin)
            ->get(route('admin.definicoes.index'))
            ->assertInertia(fn (Assert $page) => $page->where('canEditLogo', false));
    }

    public function test_the_settings_page_shows_the_logo_to_the_owner(): void
    {
        $media = Media::factory()->create(['path' => 'media/x.png']);
        app(SettingService::class)->set(ThemeSettings::KEY, ['logo' => $media->id]);

        $this->actingAs(User::factory()->owner()->create())
            ->get(route('admin.definicoes.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canEditLogo', true)
                ->where('logo', ['id' => $media->id, 'url' => '/storage/media/x.png']));
    }

    public function test_logo_can_be_removed(): void
    {
        $media = Media::factory()->create();
        app(SettingService::class)->set(ThemeSettings::KEY, ['logo' => $media->id]);

        $this->actingAs(User::factory()->owner()->create())
            ->patch(route('admin.definicoes.logotipo'), ['logo' => null])
            ->assertSessionHasNoErrors();

        $this->assertNull(app(ThemeSettings::class)->values()['logo']);
    }

    public function test_the_logo_must_be_an_existing_media(): void
    {
        $this->actingAs(User::factory()->owner()->create())
            ->patch(route('admin.definicoes.logotipo'), ['logo' => 999])
            ->assertSessionHasErrors('logo');
    }

    public function test_the_html_title_uses_the_brand(): void
    {
        $this->rename('Oficina do Rui');

        // Fora da montra (sem SEO) o titulo sem SSR e so o nome da loja.
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertSee('<title>Oficina do Rui</title>', false);
    }

    public function test_without_ssr_a_store_page_keeps_its_seo_title(): void
    {
        $this->rename('Oficina do Rui');

        // O mesmo titulo que o og:title e que o <Head> do React poria.
        $this->get(route('home'))
            ->assertSee('<title>Peças impressas em 3D, feitas em Portugal - Oficina do Rui</title>', false);
    }

    public function test_the_settings_page_shows_the_current_brand(): void
    {
        $this->rename('Oficina do Rui', 'peças em PETG');

        $this->get(route('admin.definicoes.index'))->assertInertia(fn (Assert $page) => $page
            ->where('brand', ['name' => 'Oficina do Rui', 'tagline' => 'peças em PETG', 'logo' => null]));
    }

    /**
     * O Inertia junta as props partilhadas e as da pagina so ao primeiro
     * nivel: o `brand` das Definicoes tapa o partilhado, e sem o logotipo a
     * barra lateral mostrava o "12" justamente onde ele se escolhe.
     */
    public function test_the_settings_pages_keep_the_logo_in_the_brand(): void
    {
        $media = Media::factory()->create(['path' => 'media/x.png']);
        app(SettingService::class)->set(ThemeSettings::KEY, ['logo' => $media->id]);
        $this->actingAs(User::factory()->admin()->create());

        foreach (['admin.definicoes.index', 'admin.definicoes.producao'] as $route) {
            $this->get(route($route))->assertInertia(fn (Assert $page) => $page
                ->where('brand.logo', '/storage/media/x.png'));
        }
    }

    public function test_the_name_is_trimmed_and_the_tagline_may_be_empty(): void
    {
        $this->rename('  Oficina do Rui  ', '');

        $brand = app(BrandSettings::class);
        $this->assertSame('Oficina do Rui', $brand->name());
        $this->assertSame('', $brand->tagline());
    }

    public function test_the_name_is_required_and_short(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patch(route('admin.definicoes.marca'), ['name' => ''])
            ->assertSessionHasErrors('name');

        $this->actingAs($admin)
            ->patch(route('admin.definicoes.marca'), ['name' => str_repeat('a', 41)])
            ->assertSessionHasErrors('name');
    }

    public function test_only_admins_can_rename_the_shop(): void
    {
        $this->actingAs(User::factory()->create())
            ->patch(route('admin.definicoes.marca'), ['name' => 'Roubada'])
            ->assertRedirect(route('login'));

        $this->actingAs(User::factory()->production()->create())
            ->patch(route('admin.definicoes.marca'), ['name' => 'Roubada'])
            ->assertForbidden();

        $this->assertNotSame('Roubada', app(BrandSettings::class)->name());
    }

    public function test_emails_are_signed_with_the_brand(): void
    {
        // O APP_NAME de producao e "12studio": sem o fixar aqui, o teste so
        // falhava nas maquinas cujo .env o tem (no Jenkins vale "Laravel").
        config(['app.name' => '12studio']);
        app()->setLocale('pt');

        $this->rename('Oficina do Rui');

        $order = Order::factory()->create();
        $this->assertStringContainsString('Oficina do Rui', (new OrderShippedMail($order))->render());

        $owner = User::factory()->owner()->create();
        $staff = User::factory()->production()->create();
        $mail = new StaffAccountChangedMail($staff, $owner, 'Conta criada');

        $mail->assertHasSubject("Equipa Oficina do Rui: Conta criada — {$staff->name}");
        $this->assertStringContainsString('Oficina do Rui', $mail->render());
        $this->assertStringNotContainsString('12studio', $mail->render());
        $this->assertStringContainsString('Todos os direitos reservados.', $mail->render());
    }

    public function test_the_mcp_server_introduces_itself_with_the_brand(): void
    {
        Mail::fake();
        config(['mcp.enabled' => true]);
        app(ClientRepository::class)->createPersonalAccessGrantClient('Chaves de API', 'users');

        $this->rename('Oficina do Rui');

        $admin = User::factory()->admin()->create();
        $token = app(ApiKeyService::class)->create($admin, 'Teste', ApiKeyService::ACCESS_READ, 30)['token'];

        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'teste', 'version' => '1.0'],
            ],
        ], [
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => "Bearer {$token}",
        ]);

        $response->assertOk();
        $this->assertSame('Oficina do Rui', $response->json('result.serverInfo.name'));
        $this->assertStringContainsString('Oficina do Rui', (string) $response->json('result.instructions'));
    }

    public function test_the_api_key_command_uses_a_slug_of_the_brand(): void
    {
        $this->rename('Oficina do Rui');

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('admin.chaves-api.index'))
            ->assertInertia(fn (Assert $page) => $page->where('mcpServerName', 'oficina-do-rui'));
    }
}
