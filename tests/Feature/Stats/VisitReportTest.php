<?php

namespace Tests\Feature\Stats;

use App\Models\SiteDailyCount;
use App\Models\SiteVisitHit;
use App\Stats\DailyCounter;
use App\Stats\OnlineNow;
use App\Stats\VisitReport;
use App\Stats\VisitStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

/**
 * O relatorio das visitas: so le (contadores diarios e a amostra do percurso).
 */
class VisitReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-15 12:30:00');
    }

    private function report(): VisitReport
    {
        return app(VisitReport::class);
    }

    private function daily(string $day, string $metric, string $dimension, string $value, int $count): void
    {
        SiteDailyCount::query()->create([
            'day' => $day,
            'metric' => $metric,
            'dimension' => $dimension,
            'value' => $value,
            'count' => $count,
        ]);
    }

    private function hit(string $visit, string $path, string $seenAt, ?string $lastSeenAt = null): void
    {
        SiteVisitHit::query()->create([
            'visit_id' => $visit,
            'path' => $path,
            'kind' => 'page',
            'seen_at' => $seenAt,
            'last_seen_at' => $lastSeenAt ?? $seenAt,
        ]);
    }

    public function test_ontem_a_mesma_hora_soma_so_as_horas_ate_a_hora_atual(): void
    {
        foreach (['09' => 3, '12' => 2, '13' => 5, '23' => 7] as $hour => $count) {
            $this->daily('2026-12-14', DailyCounter::ENTRY, 'hour', $hour, $count);
        }
        // Hoje e anteontem nao entram nesta soma.
        $this->daily('2026-12-15', DailyCounter::ENTRY, 'hour', '10', 4);
        $this->daily('2026-12-13', DailyCounter::ENTRY, 'hour', '10', 9);
        $this->daily('2026-12-15', DailyCounter::ENTRY, '', '', 6);
        $this->daily('2026-12-14', DailyCounter::ENTRY, '', '', 17);

        $now = $this->report()->now(now());

        $this->assertSame(5, $now['entriesYesterdaySameHour']);
        $this->assertSame(6, $now['entriesToday']);
        $this->assertSame('2026-12-13', $now['since']);
    }

    public function test_sem_historico_a_contagem_vem_desligada_e_sem_data(): void
    {
        $now = $this->report()->now(now());

        $this->assertFalse($now['enabled']);
        $this->assertNull($now['since']);
        $this->assertSame(0, $now['entriesToday']);
        $this->assertSame(['total' => 0, 'product' => 0], $now['online']);

        app(VisitStats::class)->enableCounting();

        $this->assertTrue($this->report()->now(now())['enabled']);
    }

    public function test_o_online_agora_vem_da_cache_e_uma_falha_conta_como_zeros(): void
    {
        OnlineNow::touch('aaa', true);
        OnlineNow::touch('bbb', false);

        $this->assertSame(['total' => 2, 'product' => 1], $this->report()->now(now())['online']);

        Cache::partialMock()
            ->shouldReceive('get')
            ->with(OnlineNow::KEY, [])
            ->andThrow(new RuntimeException('cache em baixo'));

        $this->assertSame(['total' => 0, 'product' => 0], $this->report()->now(now())['online']);
    }

    public function test_a_amostra_conta_visit_ids_distintos(): void
    {
        $this->hit('v1', '/', '2026-12-15 10:00:00');
        $this->hit('v1', '/produtos/a', '2026-12-15 10:01:00');
        $this->hit('v2', '/', '2026-12-14 09:00:00');
        // Fora do periodo de 7 dias.
        $this->hit('v3', '/', '2026-11-01 09:00:00');

        $this->assertSame(2, $this->report()->range(7, now())['sample']['visits']);
        $this->assertSame(3, $this->report()->range(90, now())['sample']['visits']);
    }

    public function test_a_saida_e_o_ultimo_path_de_cada_visita(): void
    {
        $this->hit('v1', '/', '2026-12-15 10:00:00');
        $this->hit('v1', '/produtos/a', '2026-12-15 10:01:00');
        $this->hit('v1', '/carrinho', '2026-12-15 10:02:00');
        $this->hit('v2', '/', '2026-12-15 11:00:00');
        $this->hit('v2', '/carrinho', '2026-12-15 11:01:00');
        $this->hit('v3', '/', '2026-12-15 12:00:00');

        $exits = $this->report()->range(7, now())['sample']['exits'];

        $this->assertSame([
            ['path' => '/carrinho', 'visits' => 2],
            ['path' => '/', 'visits' => 1],
        ], $exits);
    }

    public function test_os_percursos_sao_as_tres_primeiras_paginas_por_ordem_de_seen_at(): void
    {
        // Inseridas fora de ordem: conta o seen_at, nao o id.
        $this->hit('v1', '/b', '2026-12-15 10:01:00');
        $this->hit('v1', '/a', '2026-12-15 10:00:00');
        $this->hit('v1', '/d', '2026-12-15 10:03:00');
        $this->hit('v1', '/c', '2026-12-15 10:02:00');
        $this->hit('v2', '/a', '2026-12-15 11:00:00');
        $this->hit('v2', '/b', '2026-12-15 11:01:00');
        $this->hit('v2', '/c', '2026-12-15 11:02:00');
        $this->hit('v3', '/x', '2026-12-15 12:00:00');

        $paths = $this->report()->range(7, now())['sample']['paths'];

        $this->assertSame(['steps' => ['/a', '/b', '/c'], 'visits' => 2], $paths[0]);
        $this->assertSame(['steps' => ['/x'], 'visits' => 1], $paths[1]);
        $this->assertCount(2, $paths);
    }

    public function test_o_tempo_medio_e_a_media_de_ultimo_visto_menos_primeira_entrada(): void
    {
        // v1: 10:00 -> 10:02:30 = 150 s (o maximo de last_seen_at conta).
        $this->hit('v1', '/', '2026-12-15 10:00:00', '2026-12-15 10:00:20');
        $this->hit('v1', '/a', '2026-12-15 10:01:00', '2026-12-15 10:02:30');
        // v2: 11:00:00 -> 11:00:50 = 50 s.
        $this->hit('v2', '/', '2026-12-15 11:00:00', '2026-12-15 11:00:50');

        $this->assertSame(100, $this->report()->range(7, now())['sample']['avgSeconds']);
    }

    public function test_o_mesmo_visit_id_com_mais_de_30_minutos_de_pausa_sao_duas_visitas(): void
    {
        // O separador ficou aberto tres dias: duas visitas, cada uma com a
        // sua saida, o seu percurso e o seu tempo.
        $this->hit('v1', '/', '2026-12-10 10:00:00', '2026-12-10 10:00:30');
        $this->hit('v1', '/produtos/a', '2026-12-10 10:01:00', '2026-12-10 10:02:00');
        $this->hit('v1', '/carrinho', '2026-12-13 15:00:00', '2026-12-13 15:01:00');

        $sample = $this->report()->range(7, now())['sample'];

        $this->assertSame(2, $sample['visits']);
        $this->assertSame([
            ['path' => '/carrinho', 'visits' => 1],
            ['path' => '/produtos/a', 'visits' => 1],
        ], $sample['exits']);
        $this->assertSame([
            ['steps' => ['/', '/produtos/a'], 'visits' => 1],
            ['steps' => ['/carrinho'], 'visits' => 1],
        ], $sample['paths']);
        // (120 + 60) / 2, e nao os tres dias.
        $this->assertSame(90, $sample['avgSeconds']);
    }

    public function test_uma_pausa_ate_30_minutos_continua_a_mesma_visita(): void
    {
        $this->hit('v1', '/', '2026-12-15 10:00:00', '2026-12-15 10:05:00');
        $this->hit('v1', '/a', '2026-12-15 10:35:00', '2026-12-15 10:36:00');

        $sample = $this->report()->range(7, now())['sample'];

        $this->assertSame(1, $sample['visits']);
        $this->assertSame(2160, $sample['avgSeconds']);
    }

    public function test_so_contam_as_visitas_que_comecam_dentro_do_periodo(): void
    {
        // O periodo de 7 dias comeca a 2026-12-09 00:00.
        // v1 comecou antes e continuou depois da meia-noite: nao conta, nem
        // aparece cortada a meio.
        $this->hit('v1', '/a', '2026-12-08 23:50:00', '2026-12-08 23:55:00');
        $this->hit('v1', '/b', '2026-12-09 00:10:00', '2026-12-09 00:11:00');
        // v2: a pausa e longa, a segunda parte e uma visita nova, dentro.
        $this->hit('v2', '/c', '2026-12-08 22:00:00', '2026-12-08 22:01:00');
        $this->hit('v2', '/d', '2026-12-09 01:00:00', '2026-12-09 01:02:00');

        $sample = $this->report()->range(7, now())['sample'];

        $this->assertSame(1, $sample['visits']);
        $this->assertSame([['path' => '/d', 'visits' => 1]], $sample['exits']);
        $this->assertSame([['steps' => ['/d'], 'visits' => 1]], $sample['paths']);
        $this->assertSame(120, $sample['avgSeconds']);
    }

    public function test_sem_amostra_o_tempo_medio_e_zero(): void
    {
        $sample = $this->report()->range(7, now())['sample'];

        $this->assertSame(['visits' => 0, 'exits' => [], 'paths' => [], 'avgSeconds' => 0], $sample);
    }

    public function test_um_intervalo_invalido_usa_30_dias(): void
    {
        $report = $this->report()->range(45, now());

        $this->assertCount(30, $report['days']);
        $this->assertCount(7, $this->report()->range(7, now())['days']);
        $this->assertCount(90, $this->report()->range(90, now())['days']);
    }

    public function test_os_dias_vem_completos_com_zeros_e_acabam_hoje(): void
    {
        $this->daily('2026-12-14', DailyCounter::ENTRY, '', '', 4);
        $this->daily('2026-12-15', DailyCounter::ENTRY, '', '', 2);
        // Fora do intervalo.
        $this->daily('2026-12-01', DailyCounter::ENTRY, '', '', 50);

        $days = $this->report()->range(7, now())['days'];

        $this->assertSame(['day' => '2026-12-09', 'entries' => 0], $days[0]);
        $this->assertSame(['day' => '2026-12-14', 'entries' => 4], $days[5]);
        $this->assertSame(['day' => '2026-12-15', 'entries' => 2], $days[6]);
    }

    public function test_as_listas_somam_o_periodo_e_ficam_no_top_10(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->daily('2026-12-15', DailyCounter::PAGE_VIEW, 'path', "/p{$i}", $i);
        }
        $this->daily('2026-12-14', DailyCounter::PAGE_VIEW, 'path', '/p1', 100);
        $this->daily('2026-12-15', DailyCounter::ENTRY, 'source', 'google', 3);
        $this->daily('2026-12-14', DailyCounter::ENTRY, 'source', 'google', 4);
        $this->daily('2026-12-15', DailyCounter::ENTRY, 'source', 'direct', 2);
        $this->daily('2026-12-15', DailyCounter::ENTRY, 'device', 'mobile', 5);
        $this->daily('2026-12-15', DailyCounter::ENTRY, 'country', 'PT', 6);
        $this->daily('2026-12-15', DailyCounter::ENTRY, 'country', 'XX', 1);

        $report = $this->report()->range(7, now());

        $this->assertCount(10, $report['pages']);
        $this->assertSame(['path' => '/p1', 'views' => 101], $report['pages'][0]);
        $this->assertSame(['path' => '/p12', 'views' => 12], $report['pages'][1]);
        $this->assertSame([
            ['source' => 'google', 'entries' => 7],
            ['source' => 'direct', 'entries' => 2],
        ], $report['sources']);
        $this->assertSame([['device' => 'mobile', 'entries' => 5]], $report['devices']);
        $this->assertSame([
            ['country' => 'PT', 'entries' => 6],
            ['country' => 'XX', 'entries' => 1],
        ], $report['countries']);
    }

    public function test_o_funil_soma_cada_degrau_no_periodo(): void
    {
        foreach ([
            DailyCounter::ENTRY => 10,
            DailyCounter::PRODUCT_VIEW => 8,
            DailyCounter::CART => 4,
            DailyCounter::EMAIL => 1,
            DailyCounter::ACCOUNT => 3,
            DailyCounter::CHECKOUT => 2,
            DailyCounter::ORDER => 1,
        ] as $metric => $count) {
            $this->daily('2026-12-15', $metric, '', '', $count);
            $this->daily('2026-12-14', $metric, '', '', $count);
            $this->daily('2026-12-01', $metric, '', '', 1000);
        }
        // A dimensao da origem nao entra no total das entradas.
        $this->daily('2026-12-15', DailyCounter::ENTRY, 'source', 'google', 99);

        $this->assertSame([
            'entries' => 20,
            'productViews' => 16,
            'carts' => 8,
            'emails' => 2,
            'accounts' => 6,
            'checkouts' => 4,
            'orders' => 2,
        ], $this->report()->range(7, now())['funnel']);
    }

    public function test_o_since_e_o_dia_mais_antigo_com_contadores_e_o_journeys_acompanha_o_interruptor(): void
    {
        $this->daily('2026-10-01', DailyCounter::PAGE_VIEW, 'path', '/', 1);
        $this->daily('2026-11-01', DailyCounter::ENTRY, '', '', 1);

        $report = $this->report()->range(7, now());

        $this->assertSame('2026-10-01', $report['since']);
        $this->assertFalse($report['enabled']);
        $this->assertFalse($report['journeys']);

        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();

        $report = $this->report()->range(7, now());

        $this->assertTrue($report['enabled']);
        $this->assertTrue($report['journeys']);
    }
}
