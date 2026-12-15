<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Automations\Automations;
use App\Email\SendingRules;
use App\Email\Tracking\ClickTracking;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Marketing\CartReminderSwitch;
use App\Marketing\MarketingStats;
use App\Marketing\SeasonalCalendar;
use App\Marketing\ViewTracking;
use App\Models\MarketingDate;
use App\Models\Newsletter;
use App\Support\LisbonTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O painel de Marketing: o mes (e o anterior, para comparar), as campanhas
 * agendadas, as automacoes ligadas, o interruptor da medicao de cliques e as
 * horas e o limite de envio e as proximas datas sazonais. So numeros e assuntos: nenhum email aparece na
 * pagina.
 *
 * Ligar ou desligar a medicao e mudar as horas e o limite de envio sao so do
 * dono, com a password confirmada ha pouco (a rota). Ligar so depois de a
 * politica de privacidade falar dos cliques.
 */
class DashboardController extends Controller
{
    public function __construct(private readonly Automations $automations) {}

    public function index(AdminActionRequest $request, ClickTracking $tracking, ViewTracking $viewTracking, CartReminderSwitch $cartReminder, SendingRules $rules, SeasonalCalendar $calendar): Response
    {
        $now = CarbonImmutable::now();
        $thisMonth = $now->setTimezone((string) config('email.timezone'))->startOfMonth();

        $scheduled = Newsletter::query()
            ->where('status', Newsletter::STATUS_SCHEDULED)
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->get(['id', 'subject', 'scheduled_at']);

        $today = $calendar->today();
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
            // As datas dos proximos 90 dias (o "hoje" e o de Lisboa), as do
            // catalogo para mostrar ou esconder e as do dono para apagar.
            'calendar' => [
                'today' => $today->toDateString(),
                'upcoming' => $calendar->upcoming($today, SeasonalCalendar::DEFAULT_DAYS),
                'catalogue' => $calendar->catalogue(),
                'own' => MarketingDate::query()->orderBy('month')->orderBy('day')->orderBy('id')->get()
                    ->map(fn (MarketingDate $date): array => [
                        'id' => $date->id,
                        'name' => $date->name,
                        'month' => $date->month,
                        'day' => $date->day,
                        'lead_days' => $date->lead_days,
                        'subject' => $date->subject,
                    ])->all(),
                'limits' => ['lead_days' => MarketingDate::MAX_LEAD_DAYS],
            ],
            'statsDays' => AutomationController::STATS_DAYS,
            'clickTracking' => $tracking->enabled(),
            'viewTracking' => $viewTracking->enabled(),
            'cartReminderWithoutConsent' => $cartReminder->enabled(),
            'canToggle' => $request->user()?->isOwner() === true,
            'sendingRules' => [
                ...$rules->toArray(),
                'limits' => [
                    'opens' => [SendingRules::OPENS_MIN, SendingRules::OPENS_MAX],
                    'closes' => [SendingRules::CLOSES_MIN, SendingRules::CLOSES_MAX],
                    'daily_cap' => [SendingRules::CAP_MIN, SendingRules::CAP_MAX],
                ],
            ],
        ]);
    }

    /** Grava as horas e o limite de envio. Os emails ja a espera saem a hora que tinham e passam entao pelas regras novas. */
    public function rules(AdminActionRequest $request, SendingRules $rules): RedirectResponse
    {
        $data = $request->validate([
            'opens' => ['required', 'integer', 'between:'.SendingRules::OPENS_MIN.','.SendingRules::OPENS_MAX],
            'closes' => ['required', 'integer', 'between:'.SendingRules::CLOSES_MIN.','.SendingRules::CLOSES_MAX],
            'daily_cap' => ['required', 'integer', 'between:'.SendingRules::CAP_MIN.','.SendingRules::CAP_MAX],
        ]);

        $rules->update((int) $data['opens'], (int) $data['closes'], (int) $data['daily_cap']);

        $this->toast('Horas e limite de envio gravados.');

        return to_route('admin.marketing.dashboard');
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

    /**
     * Liga ou desliga o registo das visitas a produtos (o "Viu e não
     * comprou"). Mexer nele não apaga nada: as visitas saem sozinhas aos 90
     * dias.
     */
    public function viewTracking(AdminActionRequest $request, ViewTracking $tracking): RedirectResponse
    {
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        if ($enabled) {
            $tracking->enable();
            $this->toast('Registo de visitas a produtos ligado.');
        } else {
            $tracking->disable();
            $this->toast('Registo de visitas a produtos desligado.');
        }

        return to_route('admin.marketing.dashboard');
    }

    /**
     * Liga ou desliga o lembrete do carrinho a quem nao recusou. Ligado, a
     * caixa do finalizar passa a ser de recusa. Mexer nele nao apaga nada.
     */
    public function cartReminder(AdminActionRequest $request, CartReminderSwitch $switch): RedirectResponse
    {
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        if ($enabled) {
            $switch->enable();
            $this->toast('Lembrete a quem não recusou ligado.');
        } else {
            $switch->disable();
            $this->toast('Lembrete a quem não recusou desligado.');
        }

        return to_route('admin.marketing.dashboard');
    }
}
