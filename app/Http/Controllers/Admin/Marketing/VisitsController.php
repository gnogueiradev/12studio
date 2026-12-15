<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Stats\VisitReport;
use App\Stats\VisitStats;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A pagina "Visitas": entradas por dia, paginas, origens, aparelhos, paises,
 * o funil e, da amostra de quem aceitou "Estatisticas", o percurso. Qualquer
 * admin a ve (a equipa de producao nao); so o dono liga ou desliga os dois
 * interruptores, com a password confirmada ha pouco (a rota). Mexer neles nao
 * apaga nada.
 */
class VisitsController extends Controller
{
    public function index(AdminActionRequest $request, VisitReport $report): Response
    {
        $days = VisitReport::normalizeRange((int) $request->query('dias', VisitReport::DEFAULT_RANGE));

        // Em closures: o bloco "agora" recarrega-se sozinho (usePoll, so
        // `live`) e o relatorio do periodo, a consulta mais pesada, so corre
        // quando a pagina abre.
        return Inertia::render('admin/marketing/estatisticas', [
            'days' => fn (): int => $days,
            'report' => fn (): array => $report->range($days, CarbonImmutable::now()),
            'live' => fn (): array => $report->live(CarbonImmutable::now()),
            'canToggle' => fn (): bool => $request->user()?->isOwner() === true,
        ]);
    }

    /** Liga ou desliga a contagem. Desligar tambem desliga o percurso. */
    public function counting(AdminActionRequest $request, VisitStats $stats): RedirectResponse
    {
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        if ($enabled) {
            $stats->enableCounting();
            $this->toast('Contagem de visitas ligada.');
        } else {
            $stats->disableCounting();
            $this->toast('Contagem de visitas desligada.');
        }

        return to_route('admin.marketing.stats');
    }

    /** Liga ou desliga o percurso das visitas. So se liga com a contagem ligada. */
    public function journeys(AdminActionRequest $request, VisitStats $stats): RedirectResponse
    {
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        if ($enabled) {
            if (! $stats->countingEnabled()) {
                throw ValidationException::withMessages([
                    'enabled' => 'Liga primeiro a contagem de visitas.',
                ]);
            }

            $stats->enableJourneys();
            $this->toast('Percurso das visitas ligado.');
        } else {
            $stats->disableJourneys();
            $this->toast('Percurso das visitas desligado.');
        }

        return to_route('admin.marketing.stats');
    }
}
