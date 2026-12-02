<?php

namespace App\Mcp\Tools\Read;

use App\Campaigns\CampaignLanguage;
use App\Campaigns\CampaignType;
use App\Email\Tracking\ClickTracking;
use App\Marketing\MarketingStats;
use App\Mcp\McpFormat;
use App\Mcp\Tools\Concerns\HandlesCampaigns;
use App\Mcp\Tools\Concerns\Paginates;
use App\Mcp\Tools\StudioTool;
use App\Models\Newsletter;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * As campanhas, como a lista do backoffice: o tipo, o estado, o assunto, a
 * hora agendada (de Lisboa) e as contagens do envio. So numeros: nenhum
 * email.
 */
#[Name('campaigns_list')]
#[Title('Listar campanhas de email')]
#[Description('As campanhas de email (a newsletter e os outros tipos: launch, promo, customers, service), da mais recente para a mais antiga: id, tipo, língua ("locale": null é todas, em português), estado (draft, scheduled, sending, sent, cancelled), assunto, hora agendada (hora de Lisboa) e contagens do envio (destinatários, enviados, falhados, incertos) e "stats" (pessoas que clicaram, cliques, compras atribuídas e receita em cêntimos; "click_tracking" diz se a medição de cliques está ligada). Filtra por status e type. Para o conteúdo, o segmento e quantas pessoas recebem, usa campaign_get.')]
#[IsReadOnly]
#[IsIdempotent]
class CampaignsListTool extends StudioTool
{
    use HandlesCampaigns;
    use Paginates;

    public const STATUSES = [
        Newsletter::STATUS_DRAFT,
        Newsletter::STATUS_SCHEDULED,
        Newsletter::STATUS_SENDING,
        Newsletter::STATUS_SENT,
        Newsletter::STATUS_CANCELLED,
    ];

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(self::STATUSES)->description('Só as campanhas neste estado.'),
            'type' => $schema->string()->enum(CampaignType::ALL)->description('Só as campanhas deste tipo.'),
            ...$this->paginationSchema($schema),
        ];
    }

    public function __construct(private ClickTracking $tracking) {}

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', Rule::in(self::STATUSES)],
            'type' => ['nullable', 'string', Rule::in(CampaignType::ALL)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::PER_PAGE_MAX],
        ]);

        $query = Newsletter::query()->latest('id');

        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }

        if (isset($data['type'])) {
            // As linhas de antes dos tipos (`type` nulo) sao newsletters.
            $data['type'] === CampaignType::NEWSLETTER
                ? $query->where(fn ($where) => $where->whereNull('type')->orWhere('type', CampaignType::NEWSLETTER))
                : $query->where('type', $data['type']);
        }

        $page = $this->paginate($query, $request);

        // Os cliques e as compras da pagina, em consultas que nao crescem com ela.
        $stats = MarketingStats::campaigns(array_values(
            collect($page->items())->map(fn (Newsletter $campaign): int => $campaign->id)->all(),
        ));

        return Response::structured([
            'click_tracking' => $this->tracking->enabled(),
            'campaigns' => collect($page->items())->map(function (Newsletter $campaign) use ($stats): array {
                // A que esta a sair conta-se ao vivo; as outras guardaram os
                // numeros ao acabar (como no backoffice).
                $live = $campaign->status === Newsletter::STATUS_SENDING ? $campaign->deliveryCounts() : null;

                return [
                    'id' => $campaign->id,
                    'type' => $campaign->campaignType(),
                    'locale' => CampaignLanguage::of($campaign),
                    'status' => $campaign->status,
                    'subject' => McpFormat::untrusted($campaign->subject),
                    'scheduled_at' => $this->lisbon($campaign->scheduled_at),
                    'started_at' => $this->lisbon($campaign->started_at),
                    'finished_at' => $this->lisbon($campaign->finished_at),
                    'counts' => [
                        'recipients' => $campaign->recipients_count,
                        'sent' => $live['sent'] ?? $campaign->sent_count,
                        'failed' => $live['failed'] ?? $campaign->failed_count,
                        'unknown' => $live['unknown'] ?? $campaign->unknown_count,
                    ],
                    'stats' => $stats[$campaign->id],
                ];
            })->all(),
            'pagination' => $this->pageMeta($page),
        ]);
    }
}
