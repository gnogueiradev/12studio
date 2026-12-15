<?php

namespace App\Stats;

use App\Models\SiteDailyCount;
use App\Models\SiteVisitHit;
use App\Store\CookieConsent;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * O que o beacon das visitas (`POST /v`) faz com um pedido valido: contadores
 * diarios agregados, o "online agora" e, so com o "Percurso das visitas"
 * ligado E o cookie a aceitar "Estatisticas", uma linha do percurso.
 *
 * A decisao (robo, contagem desligada, consentimento) faz-se antes da
 * resposta; a escrita corre depois (defer) e nunca estraga nada: um erro vai
 * ao relatorio so com a classe da excecao.
 */
final class VisitRecorder
{
    /** Caminhos distintos por dia nos contadores; os seguintes contam em `/outras`. */
    public const MAX_PATHS_PER_DAY = 500;

    public const OTHER_PATH = '/outras';

    public function __construct(
        private readonly VisitStats $stats,
        private readonly VisitClassifier $classifier,
        private readonly CookieConsent $consent,
    ) {}

    /**
     * @param  array{k: string, path: string, entry?: bool, ref?: ?string, utm?: ?string, tab: string, visit?: ?string}  $beacon
     */
    public function record(Request $request, array $beacon): void
    {
        try {
            $this->decide($request, $beacon);
        } catch (Throwable $exception) {
            // A excecao original pode trazer dados (a BD).
            report(new RuntimeException('Visita por registar: '.class_basename($exception)));
        }
    }

    /**
     * @param  array{k: string, path: string, entry?: bool, ref?: ?string, utm?: ?string, tab: string, visit?: ?string}  $beacon
     */
    private function decide(Request $request, array $beacon): void
    {
        if ($request->isMethod('HEAD')
            || ! $this->stats->countingEnabled()
            || $this->classifier->isBot($request->userAgent())) {
            return;
        }

        $at = now();
        $page = $this->classifier->page($beacon['path']);
        $visit = $beacon['visit'] ?? null;

        // `allows` sozinho nao chega: o cookie guarda "statistics" mesmo depois
        // de o interruptor do percurso ser desligado.
        $journey = $visit !== null
            && $this->stats->journeysEnabled()
            && $this->consent->allows($request, CookieConsent::STATISTICS);

        $entry = ($beacon['entry'] ?? false) && $beacon['k'] === 'view'
            ? [
                'source' => $this->classifier->source(
                    $beacon['ref'] ?? null,
                    $beacon['utm'] ?? null,
                    (string) parse_url((string) config('app.url'), PHP_URL_HOST),
                ),
                'device' => $this->classifier->device($request->userAgent()),
                'country' => $this->classifier->country($request),
            ]
            : null;

        $view = $beacon['k'] === 'view';
        $tab = $beacon['tab'];

        defer(fn () => $this->write($view, $tab, $page, $entry, $journey ? $visit : null, $at));
    }

    /**
     * @param  array{path: string, kind: string}  $page
     * @param  array{source: string, device: string, country: string}|null  $entry
     */
    private function write(bool $view, string $tab, array $page, ?array $entry, ?string $visit, CarbonInterface $at): void
    {
        try {
            $product = $page['kind'] === 'product';
            $page['path'] = $this->boundedPath($page['path'], $at);

            if ($view) {
                DailyCounter::bump(DailyCounter::PAGE_VIEW, 'path', $page['path'], $at);

                if ($product) {
                    DailyCounter::bump(DailyCounter::PRODUCT_VIEW, '', '', $at);
                }

                if ($entry !== null) {
                    DailyCounter::bump(DailyCounter::ENTRY, '', '', $at);
                    DailyCounter::bump(DailyCounter::ENTRY, 'source', $entry['source'], $at);
                    DailyCounter::bump(DailyCounter::ENTRY, 'device', $entry['device'], $at);
                    DailyCounter::bump(DailyCounter::ENTRY, 'country', $entry['country'], $at);
                    DailyCounter::bump(DailyCounter::ENTRY, 'hour', $at->format('H'), $at);
                }
            }

            OnlineNow::touch($tab, $product, $at);

            if ($visit === null) {
                return;
            }

            if ($view) {
                SiteVisitHit::query()->create([
                    'visit_id' => $visit,
                    'path' => $page['path'],
                    'kind' => $page['kind'],
                    'seen_at' => $at,
                    'last_seen_at' => $at,
                ]);

                return;
            }

            // Um ping nunca cria linha: so prolonga a ultima pagina da visita.
            $latest = SiteVisitHit::query()
                ->where('visit_id', $visit)
                ->orderByDesc('seen_at')
                ->orderByDesc('id')
                ->first();

            $latest?->update(['last_seen_at' => $at]);
        } catch (Throwable $exception) {
            // A excecao original pode trazer dados (a BD).
            report(new RuntimeException('Visita por registar: '.class_basename($exception)));
        }
    }

    /**
     * Um caminho novo so entra nos contadores do dia enquanto houver lugar:
     * passado o teto, o resto soma em `/outras` (sem isto, caminhos lixo
     * enchiam a tabela).
     */
    private function boundedPath(string $path, CarbonInterface $at): string
    {
        $base = SiteDailyCount::query()
            ->where('day', $at->toDateString())
            ->where('metric', DailyCounter::PAGE_VIEW)
            ->where('dimension', 'path');

        if ((clone $base)->where('value', $path)->exists()) {
            return $path;
        }

        $max = (int) config('stats.max_paths_per_day', self::MAX_PATHS_PER_DAY);

        return $base->count() >= $max ? self::OTHER_PATH : $path;
    }
}
