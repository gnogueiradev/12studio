<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Automations\Automation;
use App\Automations\Automations;
use App\Automations\ReviewRequestAutomation;
use App\Email\Templates\TemplateCatalog;
use App\Email\Tracking\ClickTracking;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Marketing\MarketingStats;
use App\Models\Automation as AutomationState;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * As automacoes no backoffice: a lista (com os numeros dos ultimos 30 dias e
 * quantos emails saem se se ligar agora), ligar, desligar e o link do pedido
 * de opiniao. Nenhum email aparece na pagina.
 *
 * Ligar leva o `dueCount` que o dialogo mostrou: se entretanto mudou, recusa
 * e nada muda (quem liga ve sempre quantos emails vao sair).
 */
class AutomationController extends Controller
{
    /** Os numeros da pagina sao dos ultimos dias. */
    public const STATS_DAYS = 30;

    public function __construct(private readonly Automations $automations) {}

    public function index(Request $request, ClickTracking $tracking): Response
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $now = CarbonImmutable::now();
        $catalog = TemplateCatalog::all();
        $states = AutomationState::query()
            ->with('enabledBy:id,name')
            ->get()
            ->keyBy('key');

        $rows = [];

        foreach ($this->automations->all() as $key => $automation) {
            $state = $states->get($key);
            $templates = array_values(array_filter(
                $automation->templateKeys(),
                fn (string $template): bool => isset($catalog[$template]),
            ));
            $switch = $automation->externalEnabled();
            $external = $switch !== null;

            $rows[] = [
                'key' => $key,
                'label' => $automation->label(),
                'description' => $automation->description(),
                // Todas as que pode usar: o carrinho e o pagamento abandonados
                // saem como cliente ou, a quem nao e cliente, como marketing.
                'families' => $automation->families(),
                'external' => $external,
                // O mesmo que `Automations::enabled`, com as linhas ja lidas.
                'enabled' => $switch ?? ($state?->enabled_at !== null),
                // O interruptor proprio nao guarda quem nem quando.
                'enabledAt' => $external ? null : $state?->enabled_at?->format('Y-m-d H:i'),
                'changedBy' => $external ? null : $state?->enabledBy?->name,
                'templates' => array_map(
                    fn (string $template): array => ['key' => $template, 'label' => $catalog[$template]->label],
                    $templates,
                ),
                'settings' => $key === ReviewRequestAutomation::KEY
                    ? ['url' => ReviewRequestAutomation::reviewUrl()]
                    : null,
                // Null se a contagem falhou: a pagina mostra "—" e nao deixa ligar.
                'dueCount' => $this->automations->tryDueCount($key, $now),
                'stats' => $this->automations->stats($key, $now->subDays(self::STATS_DAYS)),
                // Cliques e compras atribuidas, na mesma janela.
                'results' => MarketingStats::automation($key, $now->subDays(self::STATS_DAYS)),
            ];
        }

        return Inertia::render('admin/automacoes/index', [
            'automations' => $rows,
            'statsDays' => self::STATS_DAYS,
            'clickTracking' => $tracking->enabled(),
        ]);
    }

    /**
     * Liga, com o numero que o dialogo mostrou (`expected`). O servidor volta
     * a contar: se mudou, o erro, e nada muda.
     */
    public function enable(AdminActionRequest $request, string $key): RedirectResponse
    {
        $automation = $this->automation($key);

        $validated = $request->validate([
            'expected' => ['required', 'integer', 'min:0'],
        ]);

        // Ja ligada (noutro separador, pelo MCP): nada muda, nem quem nem quando.
        if ($this->automations->enabled($key)) {
            return $this->unchanged($automation, 'ligada');
        }

        $dueCount = $this->automations->tryDueCount($key, CarbonImmutable::now());

        if ($dueCount === null) {
            throw ValidationException::withMessages(['expected' => 'Não deu para contar os emails desta automação. Nada mudou; tenta outra vez mais tarde.']);
        }

        if ((int) $validated['expected'] !== $dueCount) {
            throw ValidationException::withMessages(['expected' => 'O número mudou entretanto. Vê outra vez.']);
        }

        if (! $this->automations->enable($key, $request->user())) {
            return $this->unchanged($automation, 'ligada');
        }

        $this->toast("{$automation->label()}: ligada.");

        return back();
    }

    public function disable(AdminActionRequest $request, string $key): RedirectResponse
    {
        $automation = $this->automation($key);

        if (! $this->automations->disable($key, $request->user())) {
            return $this->unchanged($automation, 'desligada');
        }

        $this->toast("{$automation->label()}: desligada.");

        return back();
    }

    /** A automacao ja estava assim: a mensagem neutra, como no MCP. */
    private function unchanged(Automation $automation, string $state): RedirectResponse
    {
        $this->toast("{$automation->label()}: já está {$state}. Nada mudou.", 'info');

        return back();
    }

    /** So o pedido de opiniao tem definicoes: o link (opcional, `https://`). */
    public function settings(AdminActionRequest $request, string $key): RedirectResponse
    {
        $this->automation($key);
        abort_unless($key === ReviewRequestAutomation::KEY, 404);

        $url = $request->input('url');

        if ($url !== null && ! is_string($url)) {
            throw ValidationException::withMessages(['url' => 'O link tem de ser um endereço completo que comece por https://.']);
        }

        ReviewRequestAutomation::saveUrl($url);

        $this->toast('Link das opiniões gravado.');

        return back();
    }

    /** Uma chave fora da lista e um 404. */
    private function automation(string $key): Automation
    {
        try {
            return $this->automations->get($key);
        } catch (InvalidArgumentException) {
            abort(404);
        }
    }
}
