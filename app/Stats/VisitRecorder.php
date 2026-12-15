<?php

namespace App\Stats;

use App\Models\SiteDailyCount;
use App\Models\SiteVisitHit;
use App\Store\CookieConsent;
use App\Support\ClientIp;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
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

    /** Campanhas (`utm:`) distintas por dia nos contadores; as seguintes contam em `utm:outras`. */
    public const MAX_UTM_PER_DAY = 50;

    public const OTHER_UTM = 'utm:outras';

    /**
     * Entradas por IP por dia. Um script sem Origin nem Sec-Fetch-Site e com
     * user-agent de browser passa pelo `throttle:visit-beacon` (3000/dia):
     * acima disto a pagina conta, a entrada (e a origem, o aparelho, o pais e
     * a hora) nao.
     */
    public const MAX_ENTRIES_PER_IP = 30;

    private const ENTRY_DECAY = 86400;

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

        // So paginas da montra: um beacon com /admin/... ou /login nao conta nada.
        if (! $this->isStorePath($beacon['path'])) {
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

        $entry = ($beacon['entry'] ?? false) && $beacon['k'] === 'view' && $this->entryAllowed($request)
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
                    DailyCounter::bump(DailyCounter::ENTRY, 'source', $this->boundedSource($entry['source'], $at), $at);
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

    /**
     * Como o `boundedPath`, para as campanhas: cada `utm_source` novo era uma
     * linha para sempre. Passado o teto do dia, o resto soma em `utm:outras`.
     */
    private function boundedSource(string $source, CarbonInterface $at): string
    {
        if (! str_starts_with($source, 'utm:')) {
            return $source;
        }

        $base = SiteDailyCount::query()
            ->where('day', $at->toDateString())
            ->where('metric', DailyCounter::ENTRY)
            ->where('dimension', 'source')
            ->where('value', 'like', 'utm:%');

        if ((clone $base)->where('value', $source)->exists()) {
            return $source;
        }

        $max = (int) config('stats.max_utm_per_day', self::MAX_UTM_PER_DAY);

        return $base->count() >= $max ? self::OTHER_UTM : $source;
    }

    /**
     * O teto de entradas por IP e por dia. A chave vai em md5, como as do
     * `throttle` (ThrottleRequests): o IP nao fica escrito na cache.
     */
    private function entryAllowed(Request $request): bool
    {
        return RateLimiter::attempt(
            md5('visit-entry:'.ClientIp::key($request)),
            self::MAX_ENTRIES_PER_IP,
            static fn (): bool => true,
            self::ENTRY_DECAY,
        ) !== false;
    }

    /**
     * So conta um caminho que abre uma pagina da montra: uma rota GET com nome
     * `home` ou `store.*` (e as dos idiomas com prefixo, `i18n.home` e
     * `i18n.store.*`). Sem rota, ou com uma do backoffice ou do login da
     * equipa, a visita e deitada fora.
     */
    private function isStorePath(string $path): bool
    {
        $path = substr($path, 0, strcspn($path, '?#'));

        try {
            $route = app('router')->getRoutes()->match(Request::create($path === '' ? '/' : $path, 'GET'));
        } catch (HttpException) {
            // NotFound ou MethodNotAllowed: nao e uma pagina da montra.
            return false;
        }

        $name = Str::after((string) $route->getName(), 'i18n.');

        return $name === 'home' || str_starts_with($name, 'store.');
    }
}
