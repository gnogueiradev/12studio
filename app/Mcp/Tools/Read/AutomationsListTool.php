<?php

namespace App\Mcp\Tools\Read;

use App\Automations\Automations;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateCatalog;
use App\Email\Tracking\ClickTracking;
use App\Marketing\CartReminderSwitch;
use App\Marketing\MarketingStats;
use App\Mcp\Tools\StudioTool;
use App\Models\Automation as AutomationState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * As automacoes, como no backoffice: o estado, os numeros dos ultimos 30
 * dias e quantos emails saem se se ligar agora. Nenhum email nem dado de
 * cliente: so contagens.
 */
#[Name('automations_list')]
#[Title('Listar automações de email')]
#[Description('Os emails que a loja manda sozinha (automações): chave, nome, descrição, famílias (todas as que os emails podem usar: o carrinho e o pagamento abandonados saem como "customer" a clientes, como "marketing" a inscritos com os lembretes, ou como "reminder", o lembrete único de um carrinho a quem marcou a caixa no checkout ou, com o interruptor ligado, a quem deu o email e não recusou), se está ligada (e desde quando e por quem), os templates (chave, nome e versão; edita-os com template_get/template_save), os números dos últimos 30 dias (agendados, enviados, à espera e os que não saíram, por motivo), "results" (pessoas que clicaram, cliques, compras atribuídas e receita em cêntimos, na mesma janela; "click_tracking" diz se a medição de cliques está ligada) e "due_count": quantos emails saem já se for ligada agora (null se a contagem falhou; nesse caso não a ligues). "external" quer dizer que o interruptor é o das definições da montra (as ofertas). "cart_reminder_without_consent" diz se o lembrete do carrinho vai a quem deu o email e não recusou (só o dono o muda, no backoffice). Para ligar usa automation_enable; para desligar, automation_disable.')]
#[IsReadOnly]
#[IsIdempotent]
class AutomationsListTool extends StudioTool
{
    /** Os numeros sao dos ultimos dias, como no backoffice. */
    public const STATS_DAYS = 30;

    public function __construct(
        private Automations $automations,
        private EmailTemplates $templates,
        private ClickTracking $tracking,
        private CartReminderSwitch $cartReminder,
    ) {}

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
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
                'enabled_at' => $external ? null : $state?->enabled_at?->format('Y-m-d H:i'),
                'enabled_by' => $external ? null : $state?->enabledBy?->name,
                'templates' => array_map(
                    fn (string $template): array => [
                        'key' => $template,
                        'label' => $catalog[$template]->label,
                        'version' => $this->templates->state($template)['version'],
                    ],
                    $templates,
                ),
                // Null se a contagem falhou (vai ao relatorio de erros).
                'due_count' => $this->automations->tryDueCount($key, $now),
                'stats' => $this->automations->stats($key, $now->subDays(self::STATS_DAYS)),
                // Cliques e compras atribuidas, na mesma janela de `stats_days`.
                'results' => MarketingStats::automation($key, $now->subDays(self::STATS_DAYS)),
            ];
        }

        return Response::structured([
            'automations' => $rows,
            'stats_days' => self::STATS_DAYS,
            'click_tracking' => $this->tracking->enabled(),
            // O lembrete do carrinho a quem nao recusou (so o dono o muda, no backoffice).
            'cart_reminder_without_consent' => $this->cartReminder->enabled(),
        ]);
    }
}
