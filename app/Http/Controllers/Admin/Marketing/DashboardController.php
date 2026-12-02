<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Automations\Automations;
use App\Email\Tracking\ClickTracking;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Marketing\MarketingStats;
use App\Models\Newsletter;
use App\Support\LisbonTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O painel de Marketing: o mes (e o anterior, para comparar), as campanhas
 * agendadas, as automacoes ligadas e o interruptor da medicao de cliques.
 * So numeros e assuntos: nenhum email aparece na pagina.
 *
 * Ligar ou desligar a medicao e so do dono, com a password confirmada ha pouco
 * (a rota). Ligar so depois de a politica de privacidade falar dos cliques.
 */
class DashboardController extends Controller
{
    public function __construct(private readonly Automations $automations) {}

    public function index(AdminActionRequest $request, ClickTracking $tracking): Response
    {
        $now = CarbonImmutable::now();
        $thisMonth = $now->setTimezone((string) config('email.timezone'))->startOfMonth();

        $scheduled = Newsletter::query()
            ->where('status', Newsletter::STATUS_SCHEDULED)
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->get(['id', 'subject', 'scheduled_at']);

        $automations = [];

        foreach ($this->automations->all() as $key => $automation) {
            if (! $this->automations->enabled($key)) {
                continue;
            }

            $since = $now->subDays(AutomationController::STATS_DAYS);
            $automations[] = [
                'key' => $key,
                'label' => $automation->label(),
                'stats' => $this->automations->stats($key, $since),
                'results' => MarketingStats::automation($key, $since),
            ];
        }

        return Inertia::render('admin/marketing/painel', [
            'month' => [
                'current' => ['label' => $thisMonth->format('Y-m'), ...MarketingStats::month($thisMonth)],
                'previous' => ['label' => $thisMonth->subMonth()->format('Y-m'), ...MarketingStats::month($thisMonth->subMonth())],
            ],
            'scheduled' => $scheduled->map(fn (Newsletter $campaign): array => [
                'id' => $campaign->id,
                'subject' => $campaign->subject,
                'scheduledAt' => LisbonTime::format($campaign->scheduled_at),
            ])->values()->all(),
            'automations' => $automations,
            'statsDays' => AutomationController::STATS_DAYS,
            'clickTracking' => $tracking->enabled(),
            'canToggle' => $request->user()?->isOwner() === true,
        ]);
    }

    /** Liga ou desliga a medicao de cliques. Mexer nela nao apaga nada. */
    public function tracking(AdminActionRequest $request, ClickTracking $tracking): RedirectResponse
    {
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        if ($enabled) {
            $tracking->enable();
            $this->toast('Medição de cliques ligada.');
        } else {
            $tracking->disable();
            $this->toast('Medição de cliques desligada.');
        }

        return to_route('admin.marketing.dashboard');
    }
}
