<?php

namespace App\Mcp\Tools\Read;

use App\Customers\CustomerBase;
use App\Email\EmailFamily;
use App\Email\SendingRules;
use App\Email\Tracking\ClickTracking;
use App\Marketing\MarketingStats;
use App\Mcp\McpFormat;
use App\Mcp\Tools\Concerns\HandlesCampaigns;
use App\Mcp\Tools\StudioTool;
use App\Models\EmailSuppression;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('marketing_overview')]
#[Title('Resumo de marketing')]
#[Description('Números do marketing: inscrições na newsletter (confirmadas e por confirmar), tamanho da base de clientes, supressões por motivo, emails enviados nos últimos 30 dias por família, se a medição de cliques está ligada, as horas de envio e o limite diário ("sending_rules": opens, closes, daily_cap; só leitura, mudam-se no backoffice), os números do mês de calendário atual (enviados por família, pessoas que clicaram, compras atribuídas e receita, inscrições novas e cancelamentos), newsletters a enviar neste momento e campanhas agendadas (id, tipo, assunto e hora de Lisboa). Só contagens, sem dados de pessoas.')]
#[IsReadOnly]
#[IsIdempotent]
class MarketingOverviewTool extends StudioTool
{
    use HandlesCampaigns;

    public function __construct(private ClickTracking $tracking, private SendingRules $rules) {}

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $subscriptions = NewsletterSubscription::query()
            ->whereIn('status', [NewsletterSubscription::STATUS_CONFIRMED, NewsletterSubscription::STATUS_PENDING])
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        // Uma pessoa pode ter varias linhas (um motivo de cada vez): conta-se
        // o hash, que e o que a identifica.
        $suppressions = EmailSuppression::query()
            ->select('reason', DB::raw('count(distinct email_hash) as total'))
            ->groupBy('reason')
            ->pluck('total', 'reason');

        $sent = OutboundEmail::query()
            ->where('status', OutboundEmail::STATUS_SENT)
            ->where('sent_at', '>=', now()->subDays(30))
            ->select('family', DB::raw('count(*) as total'))
            ->groupBy('family')
            ->pluck('total', 'family');

        $sending = Newsletter::query()
            ->where('status', Newsletter::STATUS_SENDING)
            ->orderBy('id')
            ->get(['id', 'subject', 'started_at']);

        $scheduled = Newsletter::query()
            ->where('status', Newsletter::STATUS_SCHEDULED)
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->get(['id', 'type', 'subject', 'scheduled_at']);

        return Response::structured([
            'subscriptions' => [
                'confirmed' => (int) ($subscriptions[NewsletterSubscription::STATUS_CONFIRMED] ?? 0),
                'pending' => (int) ($subscriptions[NewsletterSubscription::STATUS_PENDING] ?? 0),
            ],
            'customer_base' => CustomerBase::users()->count(),
            'click_tracking' => $this->tracking->enabled(),
            // As horas (de Lisboa) e o limite por pessoa e por dia dos emails de marketing e de cliente.
            // So se mudam no backoffice, pelo dono.
            'sending_rules' => $this->rules->toArray(),
            // O mes de calendario em Lisboa, em curso.
            'month' => MarketingStats::month(CarbonImmutable::now()->setTimezone((string) config('email.timezone'))->startOfMonth()),
            'suppressions' => $this->counts($suppressions, [
                EmailSuppression::REASON_HARD_BOUNCE,
                EmailSuppression::REASON_COMPLAINT,
                EmailSuppression::REASON_MANUAL,
                EmailSuppression::REASON_ERASURE,
            ]),
            'emails_sent_last_30_days' => $this->counts($sent, EmailFamily::ALL),
            'newsletters_sending' => $sending->map(fn (Newsletter $newsletter): array => [
                'id' => $newsletter->id,
                'subject' => McpFormat::untrusted($newsletter->subject),
                // Em hora de Lisboa, como as agendadas.
                'started_at' => $this->lisbon($newsletter->started_at),
            ])->values()->all(),
            // As que saem sozinhas, pela hora (de Lisboa, como no backoffice).
            'campaigns_scheduled' => $scheduled->map(fn (Newsletter $campaign): array => [
                'id' => $campaign->id,
                'type' => $campaign->campaignType(),
                'subject' => McpFormat::untrusted($campaign->subject),
                'scheduled_at' => $this->lisbon($campaign->scheduled_at),
            ])->values()->all(),
        ]);
    }

    /**
     * Todas as chaves conhecidas, com zero onde nao ha nada: o modelo le
     * "0 queixas" em vez de ter de adivinhar se a chave faltava.
     *
     * @param  Collection<array-key, mixed>  $found
     * @param  list<string>  $keys
     * @return array<string, int>
     */
    private function counts(Collection $found, array $keys): array
    {
        $counts = [];

        foreach ($keys as $key) {
            $counts[$key] = (int) ($found[$key] ?? 0);
        }

        foreach ($found as $key => $total) {
            $counts[(string) $key] ??= (int) $total;
        }

        return $counts;
    }
}
