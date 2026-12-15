<?php

namespace Tests\Feature\Stats;

use App\Models\SiteDailyCount;
use App\Stats\DailyCounter;
use App\Stats\VisitStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class DailyCounterTest extends TestCase
{
    use RefreshDatabase;

    public function test_nada_se_conta_com_o_interruptor_desligado(): void
    {
        DailyCounter::bump(DailyCounter::ENTRY);

        $this->assertSame(0, SiteDailyCount::query()->count());
    }

    public function test_soma_na_mesma_linha_do_dia(): void
    {
        app(VisitStats::class)->enableCounting();

        DailyCounter::bump(DailyCounter::ENTRY);
        DailyCounter::bump(DailyCounter::ENTRY);
        DailyCounter::bump(DailyCounter::ENTRY);

        $this->assertSame(1, SiteDailyCount::query()->count());
        $row = SiteDailyCount::query()->firstOrFail();
        $this->assertSame(3, $row->count);
        $this->assertSame('entry', $row->metric);
        $this->assertSame('', $row->dimension);
        $this->assertSame('', $row->value);
    }

    public function test_dias_diferentes_sao_linhas_diferentes(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->travelTo('2026-12-10 10:00:00');
        DailyCounter::bump(DailyCounter::PAGE_VIEW, 'path', '/');
        $this->travelTo('2026-12-11 10:00:00');
        DailyCounter::bump(DailyCounter::PAGE_VIEW, 'path', '/');

        $this->assertSame(2, SiteDailyCount::query()->count());
        $this->assertSame(
            [1, 1],
            SiteDailyCount::query()->orderBy('day')->pluck('count')->all(),
        );
    }

    public function test_transacao_desfeita_nao_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        try {
            DB::transaction(function (): void {
                DailyCounter::bump(DailyCounter::ORDER);

                throw new RuntimeException('desfaz');
            });
        } catch (RuntimeException) {
            // esperado
        }

        $this->assertSame(0, SiteDailyCount::query()->count());
    }

    public function test_transacao_confirmada_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        DB::transaction(function (): void {
            DailyCounter::bump(DailyCounter::ORDER);
        });

        $this->assertSame(1, SiteDailyCount::query()->count());
    }

    public function test_desligar_a_contagem_desliga_o_percurso(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();
        $this->assertTrue($stats->journeysEnabled());

        $stats->disableCounting();

        $this->assertFalse($stats->countingEnabled());
        $this->assertFalse($stats->journeysEnabled());
        $stats->enableCounting();
        $this->assertFalse($stats->journeysEnabled());
    }

    public function test_percurso_nao_liga_sem_contagem(): void
    {
        $this->expectException(LogicException::class);

        app(VisitStats::class)->enableJourneys();
    }
}
