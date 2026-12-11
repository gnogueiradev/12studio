<?php

namespace Tests\Feature;

use App\Models\User;
use App\PageBuilder\PageBuilderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Guarda dos cabecalhos de seguranca. A montra renderiza HTML escrito no editor
 * do backoffice com dangerouslySetInnerHTML: o HTMLPurifier do ProductService
 * limpa-o antes de tocar na base de dados, e o CSP e a segunda rede — a que
 * apanha o que a primeira deixasse passar.
 */
class SecurityHeadersTest extends TestCase
{
    // A montra le da BD (menus, categorias do rodape) em todas as paginas.
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function alwaysPresentHeaders(): array
    {
        return [
            'nosniff' => ['X-Content-Type-Options'],
            'clickjacking' => ['X-Frame-Options'],
            'referrer' => ['Referrer-Policy'],
            'permissions' => ['Permissions-Policy'],
        ];
    }

    #[DataProvider('alwaysPresentHeaders')]
    public function test_the_storefront_carries_the_security_headers(string $header): void
    {
        $this->get('/')->assertOk()->assertHeader($header);
    }

    public function test_the_login_page_carries_them_too(): void
    {
        // O /login e a pagina que interessa: e a unica porta de entrada da loja
        // enquanto nao ha contas de cliente.
        $this->get('/login')
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_error_responses_carry_them_too(): void
    {
        // No grupo `web` faltavam nas respostas que nascem antes dele ou dos
        // middlewares a frente: 404/405 do router, 409 do Inertia, e tambem
        // o 419 do CSRF (que nos testes esta desligado) (2.a ronda de
        // seguranca de 2026-12-10).
        $responses = [
            '404' => $this->get('/isto-nao-existe-de-todo'),
            '405' => $this->get('/entrar/enviar'),
            '409' => $this->get('/', ['X-Inertia' => 'true', 'X-Inertia-Version' => 'versao-antiga']),
        ];

        foreach ($responses as $expected => $response) {
            $this->assertSame((int) $expected, $response->getStatusCode(), "Esperava {$expected}.");
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), "{$expected} sem nosniff.");
            $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), "{$expected} sem X-Frame-Options.");
            $this->assertNotNull($response->headers->get('Permissions-Policy'), "{$expected} sem Permissions-Policy.");
        }
    }

    public function test_the_content_security_policy_is_enforced(): void
    {
        // Revisao de seguranca de 2026-11-27: em Report-Only nao bloqueava
        // nada. Passou a valer depois de uma passagem no browser pela montra,
        // pela compra e pelo backoffice sem violacoes.
        $response = $this->get('/')->assertOk();

        $response->assertHeader('Content-Security-Policy');
        $this->assertNull($response->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function test_the_policy_can_go_back_to_report_only_without_a_deploy(): void
    {
        // O travao de emergencia: se uma pagina partir em producao,
        // CSP_REPORT_ONLY=true no .env volta a so registar.
        config(['security.csp_report_only' => true]);

        $response = $this->get('/')->assertOk();

        $response->assertHeader('Content-Security-Policy-Report-Only');
        $this->assertNull($response->headers->get('Content-Security-Policy'));
    }

    public function test_the_policy_closes_the_openings_that_matter(): void
    {
        $policy = (string) $this->get('/')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringContainsString("base-uri 'self'", $policy);

        // A folga que nunca pode aparecer: com ela o CSP deixava de proteger
        // contra XSS, que e a unica razao pela qual existe aqui.
        $this->assertStringNotContainsString("script-src 'unsafe-inline'", $policy);
        $this->assertStringNotContainsString('unsafe-eval', $policy);
    }

    public function test_store_pages_allow_video_frames_but_admin_does_not(): void
    {
        config(['access.store_open' => true]);
        $frames = "frame-src 'self' https://www.youtube-nocookie.com https://player.vimeo.com";
        $policy = fn ($response): string => (string) $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString($frames, $policy($this->get('/')->assertOk()));
        $this->assertStringContainsString($frames, $policy($this->get('/produtos')->assertOk()));

        // Uma landing publicada e uma pagina de outro idioma tambem levam o frame-src.
        $service = app(PageBuilderService::class);
        $published = $service->createLanding(['name' => 'Verao', 'slug' => 'verao']);
        $service->saveDraft($published, [['type' => 'banner', 'content' => ['pt' => ['title' => 'Verao']]]]);
        $service->publish($published);

        $this->assertStringContainsString($frames, $policy($this->get('/verao')->assertOk()));
        $this->assertStringContainsString($frames, $policy($this->get('/en/produtos')->assertOk()));
        $this->assertStringContainsString($frames, $policy($this->get('/en')->assertOk()));

        $admin = User::factory()->admin()->create();
        $landing = $service->createLanding(['name' => 'Natal', 'slug' => 'natal']);

        $this->assertStringContainsString($frames, $policy($this->actingAs($admin)->get(route('admin.montra.preview', $landing))->assertOk()));

        // O resto do backoffice fica como estava.
        $response = $this->actingAs($admin)->get(route('admin.montra.paginas.index'))->assertOk();
        $this->assertStringNotContainsString('youtube', $policy($response));
        $this->assertStringNotContainsString('frame-src', $policy($response));
    }

    public function test_hsts_is_absent_over_plain_http(): void
    {
        // Metade da guarda que impede envenenar o localhost de quem desenvolve:
        // um HSTS gravado a partir de dev obriga TODOS os projetos da maquina a
        // HTTPS, e so se desfaz em chrome://net-internals/#hsts.
        $this->get('/')->assertOk()->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_is_absent_outside_production_even_over_https(): void
    {
        // A outra metade: TLS sozinho nao chega. Um staging em HTTPS no mesmo
        // dominio nao pode gravar HSTS pela producao.
        $this->get('/', ['X-Forwarded-Proto' => 'https'])
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_is_sent_in_production_over_https(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->get('/', ['X-Forwarded-Proto' => 'https'])
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }
}
