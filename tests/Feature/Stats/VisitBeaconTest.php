<?php

namespace Tests\Feature\Stats;

use App\Models\SiteDailyCount;
use App\Models\SiteVisitHit;
use App\Services\SettingService;
use App\Stats\OnlineNow;
use App\Stats\VisitStats;
use App\Store\CookieConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * O beacon das visitas (POST /v): classifica, soma contadores, marca o
 * "online agora" e, so com consentimento, grava o percurso.
 */
class VisitBeaconTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true, 'app.url' => 'https://12studio.test']);
        $this->travelTo('2026-12-15 14:30:00');
        Cache::forget(OnlineNow::KEY);
    }

    private function acceptStatistics(): static
    {
        return $this->withCookie(CookieConsent::COOKIE, (string) json_encode([
            'v' => CookieConsent::VERSION,
            'id' => (string) Str::uuid(),
            'c' => [CookieConsent::STATISTICS],
            'o' => [CookieConsent::MEDIA, CookieConsent::STATISTICS],
            't' => now()->timestamp,
        ]));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function beacon(array $overrides = []): array
    {
        return [...[
            'k' => 'view',
            'path' => '/produtos/vaso',
            'entry' => true,
            'ref' => 'https://www.google.com/',
            'utm' => null,
            'tab' => 'tabAAAAAAAA',
            'visit' => 'visitAAAAAAAA',
        ], ...$overrides];
    }

    /** @param array<string, mixed> $payload */
    private function send(array $payload, string $agent = self::CHROME): TestResponse
    {
        return $this->withCredentials()->withHeader('User-Agent', $agent)->postJson('/v', $payload);
    }

    private function counted(string $metric, string $dimension = '', string $value = ''): int
    {
        return (int) SiteDailyCount::query()
            ->where('metric', $metric)->where('dimension', $dimension)->where('value', $value)
            ->sum('count');
    }

    public function test_nada_se_conta_com_a_contagem_desligada(): void
    {
        $this->send($this->beacon())->assertNoContent();

        $this->assertSame(0, SiteDailyCount::query()->count());
        $this->assertSame(0, SiteVisitHit::query()->count());
        $this->assertSame(0, OnlineNow::count()['total']);
    }

    public function test_uma_entrada_soma_as_cinco_linhas(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->send($this->beacon())->assertNoContent();

        $this->assertSame(1, $this->counted('entry'));
        $this->assertSame(1, $this->counted('entry', 'source', 'google'));
        $this->assertSame(1, $this->counted('entry', 'device', 'desktop'));
        $this->assertSame(1, $this->counted('entry', 'country', 'XX'));
        $this->assertSame(1, $this->counted('entry', 'hour', '14'));
        $this->assertSame(1, $this->counted('page_view', 'path', '/produtos/vaso'));
        $this->assertSame(1, $this->counted('product_view'));
        $this->assertSame(['total' => 1, 'product' => 1], OnlineNow::count());
    }

    public function test_sem_entrada_so_conta_a_pagina(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->send($this->beacon(['entry' => false, 'path' => '/']))->assertNoContent();

        $this->assertSame(0, $this->counted('entry'));
        $this->assertSame(1, $this->counted('page_view', 'path', '/'));
        $this->assertSame(0, $this->counted('product_view'));
        $this->assertSame(['total' => 1, 'product' => 0], OnlineNow::count());
    }

    public function test_o_utm_tem_prioridade_na_entrada_e_a_hora_vem_com_dois_digitos(): void
    {
        app(VisitStats::class)->enableCounting();
        $this->travelTo('2026-12-15 06:05:00');

        $this->send($this->beacon(['utm' => 'newsletter', 'path' => '/']))->assertNoContent();

        $this->assertSame(1, $this->counted('entry', 'source', 'utm:newsletter'));
        $this->assertSame(1, $this->counted('entry', 'hour', '06'));
    }

    public function test_um_robo_nao_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->send($this->beacon(), 'Googlebot/2.1 (+http://www.google.com/bot.html)')->assertNoContent();

        $this->assertSame(0, SiteDailyCount::query()->count());
        $this->assertSame(0, OnlineNow::count()['total']);
    }

    public function test_um_ping_so_marca_online_e_nao_soma_paginas(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->send($this->beacon(['k' => 'ping', 'entry' => false]))->assertNoContent();

        $this->assertSame(0, SiteDailyCount::query()->count());
        $this->assertSame(1, OnlineNow::count()['total']);
    }

    public function test_sem_consentimento_nao_ha_percurso_mesmo_com_o_interruptor_ligado(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();

        $this->send($this->beacon())->assertNoContent();

        $this->assertSame(0, SiteVisitHit::query()->count());
        $this->assertSame(1, $this->counted('entry'));
    }

    public function test_com_consentimento_mas_percurso_desligado_nao_grava(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->acceptStatistics()->send($this->beacon())->assertNoContent();

        $this->assertSame(0, SiteVisitHit::query()->count());
    }

    public function test_sem_visit_nao_ha_percurso(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();

        $this->acceptStatistics()->send($this->beacon(['visit' => null]))->assertNoContent();

        $this->assertSame(0, SiteVisitHit::query()->count());
    }

    public function test_com_consentimento_grava_o_passo_e_o_ping_atualiza_a_ultima_linha(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();

        $this->acceptStatistics()->send($this->beacon(['path' => '/']))->assertNoContent();
        $this->travelTo('2026-12-15 14:31:00');
        $this->acceptStatistics()->send($this->beacon(['path' => '/produtos/vaso', 'entry' => false]))->assertNoContent();
        $this->travelTo('2026-12-15 14:32:00');
        $this->acceptStatistics()->send($this->beacon(['k' => 'ping', 'entry' => false]))->assertNoContent();

        $this->assertSame(2, SiteVisitHit::query()->count());

        $first = SiteVisitHit::query()->orderBy('seen_at')->firstOrFail();
        $last = SiteVisitHit::query()->orderByDesc('seen_at')->firstOrFail();

        $this->assertSame('visitAAAAAAAA', $first->visit_id);
        $this->assertSame('home', $first->kind);
        $this->assertSame('14:30:00', $first->last_seen_at->format('H:i:s'));
        $this->assertSame('product', $last->kind);
        $this->assertSame('14:31:00', $last->seen_at->format('H:i:s'));
        $this->assertSame('14:32:00', $last->last_seen_at->format('H:i:s'));
    }

    public function test_um_ping_nunca_cria_linha(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();

        $this->acceptStatistics()->send($this->beacon(['k' => 'ping']))->assertNoContent();

        $this->assertSame(0, SiteVisitHit::query()->count());
    }

    public function test_o_percurso_nao_guarda_segredos_do_caminho(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();

        // Um token com a forma real (64 caracteres): so assim casa com a rota.
        $this->acceptStatistics()->send($this->beacon(['path' => '/entrar/'.str_pad('segredo123', 64, 'x')]))->assertNoContent();

        $this->assertSame('/entrar/*', SiteVisitHit::query()->firstOrFail()->path);
        $this->assertSame(0, SiteDailyCount::query()->where('value', 'like', '%segredo123%')->count());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function invalidPayloads(): array
    {
        return [
            'k desconhecido' => [['k' => 'click']],
            'sem k' => [['k' => null]],
            'path sem barra' => [['path' => 'produtos']],
            'path vazio' => [['path' => '']],
            'path enorme' => [['path' => '/'.str_repeat('a', 300)]],
            'path nao e texto' => [['path' => ['/']]],
            'entry nao e bool' => [['entry' => 'talvez']],
            'ref enorme' => [['ref' => str_repeat('a', 501)]],
            'utm enorme' => [['utm' => str_repeat('a', 81)]],
            'tab curto' => [['tab' => 'abc']],
            'tab com caracteres maus' => [['tab' => 'aaaa bbbb<script>']],
            'tab em falta' => [['tab' => null]],
            'visit mau' => [['visit' => 'visit com espaco']],
        ];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidPayloads')]
    public function test_payloads_invalidos_respondem_204_e_nao_gravam_nada(array $override): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();

        $this->acceptStatistics()->send($this->beacon($override))->assertNoContent();

        $this->assertSame(0, SiteDailyCount::query()->count());
        $this->assertSame(0, SiteVisitHit::query()->count());
        $this->assertSame(0, OnlineNow::count()['total']);
    }

    public function test_um_corpo_que_nao_e_json_responde_204(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->call('POST', '/v', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_USER_AGENT' => self::CHROME], 'isto nao e json')
            ->assertNoContent();

        $this->assertSame(0, SiteDailyCount::query()->count());
    }

    public function test_a_resposta_e_vazia_e_sem_cookie_de_sessao(): void
    {
        app(VisitStats::class)->enableCounting();

        $response = $this->send($this->beacon())->assertNoContent();

        $this->assertSame('', (string) $response->getContent());
        $this->assertSame([], $response->headers->getCookies());
        $this->assertStringNotContainsString('set-cookie', strtolower((string) $response->headers));
    }

    public function test_funciona_com_a_montra_fechada(): void
    {
        config(['access.store_open' => false]);
        app(VisitStats::class)->enableCounting();

        $this->send($this->beacon())->assertNoContent();

        $this->assertSame(1, $this->counted('entry'));
    }

    public function test_um_pedido_de_outro_site_nao_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->withHeader('Sec-Fetch-Site', 'cross-site')->send($this->beacon())->assertNoContent();
        $this->withHeader('Origin', 'https://outro-site.example')->send($this->beacon())->assertNoContent();

        $this->assertSame(0, SiteDailyCount::query()->count());
        $this->assertSame(0, OnlineNow::count()['total']);
    }

    public function test_um_pedido_do_proprio_site_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->withHeaders(['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://12studio.test'])
            ->send($this->beacon())->assertNoContent();

        $this->assertSame(1, $this->counted('entry'));
    }

    public function test_o_json_como_text_plain_do_send_beacon_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->call('POST', '/v', [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_USER_AGENT' => self::CHROME], (string) json_encode($this->beacon()))
            ->assertNoContent();

        $this->assertSame(1, $this->counted('entry'));
    }

    public function test_um_corpo_grande_demais_nao_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->send($this->beacon(['ref' => str_repeat('a', 5000)]))->assertNoContent();

        $this->assertSame(0, SiteDailyCount::query()->count());
    }

    public function test_caminhos_com_caracteres_fora_do_ascii_imprimivel_nao_contam(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->send($this->beacon(['path' => '/produtos/a b']))->assertNoContent();
        $this->send($this->beacon(['path' => "/produtos/caf\u{e9}"]))->assertNoContent();

        $this->assertSame(0, SiteDailyCount::query()->count());
    }

    public function test_um_visit_de_32_caracteres_serve_e_de_37_nao(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();

        $this->acceptStatistics()->send($this->beacon(['visit' => str_repeat('v', 32)]))->assertNoContent();
        $this->acceptStatistics()->send($this->beacon(['visit' => str_repeat('w', 37)]))->assertNoContent();

        $this->assertSame(1, SiteVisitHit::query()->count());
        $this->assertSame(str_repeat('v', 32), SiteVisitHit::query()->firstOrFail()->visit_id);
    }

    public function test_passado_o_teto_de_caminhos_do_dia_soma_em_outras(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();
        config(['stats.max_paths_per_day' => 2]);

        foreach (['/a', '/b', '/c', '/d', '/a'] as $path) {
            $this->acceptStatistics()->send($this->beacon(['path' => $path, 'entry' => false]))->assertNoContent();
        }

        $this->assertSame(2, $this->counted('page_view', 'path', '/a'));
        $this->assertSame(1, $this->counted('page_view', 'path', '/b'));
        $this->assertSame(0, $this->counted('page_view', 'path', '/c'));
        $this->assertSame(2, $this->counted('page_view', 'path', '/outras'));
        $this->assertSame(2, SiteVisitHit::query()->where('path', '/outras')->count());
    }

    public function test_passadas_30_entradas_do_mesmo_ip_no_dia_a_pagina_conta_e_a_entrada_nao(): void
    {
        app(VisitStats::class)->enableCounting();

        for ($i = 0; $i < 31; $i++) {
            $this->send($this->beacon(['path' => '/']))->assertNoContent();
        }

        $this->assertSame(31, $this->counted('page_view', 'path', '/'));
        $this->assertSame(30, $this->counted('entry'));
        $this->assertSame(30, $this->counted('entry', 'source', 'google'));
        $this->assertSame(30, $this->counted('entry', 'device', 'desktop'));
        $this->assertSame(30, $this->counted('entry', 'country', 'XX'));
        $this->assertSame(30, $this->counted('entry', 'hour', '14'));
    }

    public function test_o_teto_de_entradas_e_por_ip(): void
    {
        app(VisitStats::class)->enableCounting();

        for ($i = 0; $i < 31; $i++) {
            $this->send($this->beacon(['path' => '/']))->assertNoContent();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->send($this->beacon(['path' => '/']))->assertNoContent();

        $this->assertSame(31, $this->counted('entry'));
    }

    public function test_passadas_50_campanhas_distintas_no_dia_a_seguinte_conta_em_outras(): void
    {
        app(VisitStats::class)->enableCounting();

        for ($i = 1; $i <= 51; $i++) {
            // Um IP por campanha: o teto de entradas por IP nao entra aqui.
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.1.{$i}"])
                ->send($this->beacon(['path' => '/', 'utm' => "campanha{$i}"]))
                ->assertNoContent();
        }

        // Uma campanha que ja tem linha hoje continua a contar nela.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.2.1'])
            ->send($this->beacon(['path' => '/', 'utm' => 'campanha1']))
            ->assertNoContent();

        $this->assertSame(2, $this->counted('entry', 'source', 'utm:campanha1'));
        $this->assertSame(1, $this->counted('entry', 'source', 'utm:campanha50'));
        $this->assertSame(0, $this->counted('entry', 'source', 'utm:campanha51'));
        $this->assertSame(1, $this->counted('entry', 'source', 'utm:outras'));
        $this->assertSame(52, $this->counted('entry'));
    }

    /** @return array<string, array{0: string}> */
    public static function pathsOutsideTheShop(): array
    {
        return [
            'backoffice' => ['/admin/x'],
            'backoffice raiz' => ['/admin'],
            'login da equipa' => ['/login'],
            'inexistente com dois segmentos' => ['/nada/disto/existe'],
        ];
    }

    #[DataProvider('pathsOutsideTheShop')]
    public function test_um_caminho_fora_da_montra_nao_conta_nada(string $path): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();

        $this->acceptStatistics()->send($this->beacon(['path' => $path]))->assertNoContent();
        $this->acceptStatistics()->send($this->beacon(['path' => $path, 'k' => 'ping', 'entry' => false]))->assertNoContent();

        $this->assertSame(0, SiteDailyCount::query()->count());
        $this->assertSame(0, SiteVisitHit::query()->count());
        $this->assertSame(0, OnlineNow::count()['total']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function pathsInTheShop(): array
    {
        return [
            'inicio' => ['/', '/'],
            'produto' => ['/produtos/vaso', '/produtos/vaso'],
            'produto noutro idioma' => ['/en/produtos/vaso', '/produtos/vaso'],
            'inicio noutro idioma' => ['/fr', '/'],
            'pagina legal' => ['/privacidade', '/privacidade'],
            'landing page' => ['/natal', '/natal'],
            'link de entrada (colapsa)' => ['/entrar/'.str_repeat('a', 64), '/entrar/*'],
            'regresso do stripe (colapsa)' => ['/compra/'.str_repeat('b', 64), '/compra/*'],
            'com query' => ['/produtos?ordem=preco', '/produtos'],
        ];
    }

    #[DataProvider('pathsInTheShop')]
    public function test_um_caminho_da_montra_conta(string $path, string $counted): void
    {
        app(VisitStats::class)->enableCounting();

        $this->send($this->beacon(['path' => $path, 'entry' => false]))->assertNoContent();

        $this->assertSame(1, $this->counted('page_view', 'path', $counted));
    }

    public function test_uma_falha_na_decisao_responde_204_e_so_reporta_a_classe(): void
    {
        Exceptions::fake();
        $this->mock(SettingService::class, function ($mock): void {
            $mock->shouldReceive('get')->andThrow(new LogicException('segredo da bd'));
        });

        $this->send($this->beacon())->assertNoContent();

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Visita por registar: LogicException');
    }
}
