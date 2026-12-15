<?php

namespace App\Stats;

use App\Models\SiteDailyCount;
use App\Models\SiteVisitHit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;
use Throwable;

/**
 * O que o backoffice mostra das visitas: so le. Os numeros saem dos
 * contadores diarios (`site_daily_counts`, sem identificadores) e, do
 * percurso, da amostra de quem aceitou "Estatisticas" (`site_visit_hits`).
 *
 * Dias e horas sao os da hora da aplicacao (UTC). O painel nunca pode partir
 * por causa das estatisticas: o "online agora" vem da cache e uma falha conta
 * como zeros.
 */
final class VisitReport
{
    /** Intervalos que a pagina oferece (dias). */
    public const RANGES = [7, 30, 90];

    public const DEFAULT_RANGE = 30;

    /** Linhas em cada lista. */
    public const TOP = 10;

    /** Segundos de pausa que acabam uma visita da amostra (30 minutos). */
    public const VISIT_GAP = 1800;

    public function __construct(private readonly VisitStats $stats) {}

    /** O intervalo que a pagina mostra: `$days` fora de 7/30/90 vale 30. */
    public static function normalizeRange(int $days): int
    {
        return in_array($days, self::RANGES, true) ? $days : self::DEFAULT_RANGE;
    }

    /**
     * O bloco "agora" (o painel inicial e a pagina Visitas, que o vao
     * buscando sozinhos). Nunca parte quem o mostra: uma falha a ler vai ao
     * relatorio so com a classe da excecao e o bloco mostra zeros.
     *
     * @return array{enabled: bool, since: ?string, online: array{total: int, product: int}, entriesToday: int, entriesYesterdaySameHour: int}
     */
    public function live(CarbonInterface $now): array
    {
        try {
            return $this->now($now);
        } catch (Throwable $exception) {
            report(new RuntimeException('Visitas por ler: '.class_basename($exception)));
        }

        try {
            $enabled = $this->stats->countingEnabled();
        } catch (Throwable) {
            $enabled = false;
        }

        return [
            'enabled' => $enabled,
            'since' => null,
            'online' => ['total' => 0, 'product' => 0],
            'entriesToday' => 0,
            'entriesYesterdaySameHour' => 0,
        ];
    }

    /**
     * Os dois cartoes do painel inicial.
     *
     * @return array{enabled: bool, since: ?string, online: array{total: int, product: int}, entriesToday: int, entriesYesterdaySameHour: int}
     */
    public function now(CarbonInterface $now): array
    {
        $today = CarbonImmutable::instance($now)->startOfDay();
        $yesterday = $today->subDay();

        return [
            'enabled' => $this->stats->countingEnabled(),
            'since' => $this->since(),
            'online' => $this->online($now),
            'entriesToday' => $this->total(DailyCounter::ENTRY, $today, $today->addDay()),
            // Ontem so ate a hora de agora: comparar o dia todo de ontem com
            // meio dia de hoje dava sempre "menos".
            'entriesYesterdaySameHour' => (int) $this->counts(DailyCounter::ENTRY, 'hour', $yesterday, $today)
                ->where('value', '<=', $now->format('H'))
                ->sum('count'),
        ];
    }

    /**
     * A pagina "Visitas". `$days` fora de 7/30/90 usa 30.
     *
     * @return array{
     *     enabled: bool,
     *     journeys: bool,
     *     since: ?string,
     *     days: list<array{day: string, entries: int}>,
     *     pages: list<array{path: string, views: int}>,
     *     sources: list<array{source: string, entries: int}>,
     *     devices: list<array{device: string, entries: int}>,
     *     countries: list<array{country: string, entries: int}>,
     *     funnel: array{entries: int, productViews: int, carts: int, emails: int, accounts: int, checkouts: int, orders: int},
     *     sample: array{visits: int, exits: list<array{path: string, visits: int}>, paths: list<array{steps: list<string>, visits: int}>, avgSeconds: int},
     * }
     */
    public function range(int $days, CarbonInterface $now): array
    {
        $days = self::normalizeRange($days);
        $today = CarbonImmutable::instance($now)->startOfDay();
        $from = $today->subDays($days - 1);
        $to = $today->addDay();

        return [
            'enabled' => $this->stats->countingEnabled(),
            'journeys' => $this->stats->journeysEnabled(),
            'since' => $this->since(),
            'days' => $this->daily($from, $to, $days),
            'pages' => array_map(
                static fn (array $row): array => ['path' => $row['value'], 'views' => $row['total']],
                $this->top(DailyCounter::PAGE_VIEW, 'path', $from, $to),
            ),
            'sources' => array_map(
                static fn (array $row): array => ['source' => $row['value'], 'entries' => $row['total']],
                $this->top(DailyCounter::ENTRY, 'source', $from, $to),
            ),
            'devices' => array_map(
                static fn (array $row): array => ['device' => $row['value'], 'entries' => $row['total']],
                $this->top(DailyCounter::ENTRY, 'device', $from, $to),
            ),
            'countries' => array_map(
                static fn (array $row): array => ['country' => $row['value'], 'entries' => $row['total']],
                $this->top(DailyCounter::ENTRY, 'country', $from, $to),
            ),
            'funnel' => [
                'entries' => $this->total(DailyCounter::ENTRY, $from, $to),
                'productViews' => $this->total(DailyCounter::PRODUCT_VIEW, $from, $to),
                'carts' => $this->total(DailyCounter::CART, $from, $to),
                'emails' => $this->total(DailyCounter::EMAIL, $from, $to),
                'accounts' => $this->total(DailyCounter::ACCOUNT, $from, $to),
                'checkouts' => $this->total(DailyCounter::CHECKOUT, $from, $to),
                'orders' => $this->total(DailyCounter::ORDER, $from, $to),
            ],
            'sample' => $this->sample($from),
        ];
    }

    /**
     * @return array{total: int, product: int}
     */
    private function online(CarbonInterface $now): array
    {
        try {
            return OnlineNow::count($now);
        } catch (Throwable $exception) {
            report(new RuntimeException('Online por ler: '.class_basename($exception)));

            return ['total' => 0, 'product' => 0];
        }
    }

    /** O dia mais antigo com contadores (`Y-m-d`), ou null sem historico. */
    private function since(): ?string
    {
        $oldest = SiteDailyCount::query()->min('day');

        return is_string($oldest) ? substr($oldest, 0, 10) : null;
    }

    /**
     * Os contadores de uma metrica e dimensao no intervalo [from, to). Compara
     * com `<` no fim e nao com `<=`: assim serve `day` gravado so como data ou
     * com hora.
     *
     * @return Builder<SiteDailyCount>
     */
    private function counts(string $metric, string $dimension, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return SiteDailyCount::query()
            ->where('metric', $metric)
            ->where('dimension', $dimension)
            ->where('day', '>=', $from->toDateString())
            ->where('day', '<', $to->toDateString());
    }

    private function total(string $metric, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) $this->counts($metric, '', $from, $to)->sum('count');
    }

    /**
     * @return list<array{day: string, entries: int}>
     */
    private function daily(CarbonImmutable $from, CarbonImmutable $to, int $days): array
    {
        $byDay = [];

        foreach ($this->counts(DailyCounter::ENTRY, '', $from, $to)->get() as $row) {
            $key = $row->day->toDateString();
            $byDay[$key] = ($byDay[$key] ?? 0) + $row->count;
        }

        $list = [];

        for ($i = 0; $i < $days; $i++) {
            $day = $from->addDays($i)->toDateString();
            $list[] = ['day' => $day, 'entries' => $byDay[$day] ?? 0];
        }

        return $list;
    }

    /**
     * Os valores de uma dimensao com mais contagem no intervalo.
     *
     * @return list<array{value: string, total: int}>
     */
    private function top(string $metric, string $dimension, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->counts($metric, $dimension, $from, $to)
            ->selectRaw('value, sum(count) as total')
            ->groupBy('value')
            ->orderByDesc('total')
            ->orderBy('value')
            ->limit(self::TOP)
            ->get();

        $list = [];

        foreach ($rows as $row) {
            $list[] = ['value' => (string) $row->getAttribute('value'), 'total' => (int) $row->getAttribute('total')];
        }

        return $list;
    }

    /**
     * A amostra do percurso (so quem aceitou "Estatisticas"): as visitas, as
     * paginas de saida, os percursos mais comuns e o tempo medio. As linhas
     * lem-se por visita, ja ordenadas, sem as guardar todas em memoria.
     *
     * O id da visita vive no sessionStorage enquanto o separador estiver
     * aberto, por isso um `visit_id` pode juntar dias. Divide-se em visitas
     * logicas: mais de 30 minutos entre o fim de uma linha e o inicio da
     * seguinte comeca outra. So contam as que comecam dentro do periodo; as
     * linhas de 30 minutos antes servem so para ver se uma visita ja vinha
     * de tras.
     *
     * @return array{visits: int, exits: list<array{path: string, visits: int}>, paths: list<array{steps: list<string>, visits: int}>, avgSeconds: int}
     */
    private function sample(CarbonImmutable $from): array
    {
        $hits = SiteVisitHit::query()
            ->where('seen_at', '>=', $from->subSeconds(self::VISIT_GAP))
            ->orderBy('visit_id')
            ->orderBy('seen_at')
            ->orderBy('id')
            ->select(['id', 'visit_id', 'path', 'seen_at', 'last_seen_at'])
            ->cursor();

        $tally = new VisitTally;
        $fromTs = $from->getTimestamp();
        $current = null;
        $steps = [];
        $started = 0;
        $ended = 0;
        $previousEnd = 0;

        $flush = static function () use ($tally, &$steps, &$started, &$ended, $fromTs): void {
            if ($started >= $fromTs) {
                $tally->add($steps, $started, $ended);
            }
        };

        foreach ($hits as $hit) {
            $seen = $hit->seen_at->getTimestamp();
            $hitEnd = max($seen, $hit->last_seen_at->getTimestamp());

            if ($hit->visit_id !== $current || $seen - $previousEnd > self::VISIT_GAP) {
                $flush();
                $current = $hit->visit_id;
                $steps = [];
                $started = $seen;
                $ended = $seen;
            }

            $steps[] = $hit->path;
            $ended = max($ended, $hitEnd);
            $previousEnd = $hitEnd;
        }

        $flush();

        return [
            'visits' => $tally->visits,
            'exits' => array_map(
                static fn (array $row): array => ['path' => $row['key'], 'visits' => $row['visits']],
                $this->ranked($tally->exits),
            ),
            'paths' => array_map(
                static fn (array $row): array => [
                    'steps' => array_values(array_map('strval', (array) json_decode($row['key'], true))),
                    'visits' => $row['visits'],
                ],
                $this->ranked($tally->journeys),
            ),
            'avgSeconds' => $tally->visits > 0 ? (int) round($tally->seconds / $tally->visits) : 0,
        ];
    }

    /**
     * Os 10 mais frequentes; em empate, por ordem da chave.
     *
     * @param  array<string, int>  $counts
     * @return list<array{key: string, visits: int}>
     */
    private function ranked(array $counts): array
    {
        $rows = [];

        foreach ($counts as $key => $visits) {
            $rows[] = ['key' => (string) $key, 'visits' => $visits];
        }

        usort($rows, static fn (array $a, array $b): int => [$b['visits'], $a['key']] <=> [$a['visits'], $b['key']]);

        return array_slice($rows, 0, self::TOP);
    }
}
