<?php

namespace App\Mcp\Tools\Read;

use App\Campaigns\AbTest;
use App\Campaigns\CampaignAudience;
use App\Campaigns\CampaignLanguage;
use App\Campaigns\CampaignType;
use App\Email\Tracking\ClickTracking;
use App\Marketing\MarketingStats;
use App\Mcp\Tools\Concerns\HandlesCampaigns;
use App\Mcp\Tools\StudioTool;
use App\Models\Newsletter;
use App\Models\User;
use App\Newsletter\NewsletterSender;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Uma campanha, como o editor do backoffice a mostra: o conteudo (para o
 * `campaign_save_draft` o mandar de volta), o tipo e o segmento, e quantas
 * pessoas recebem (o `CampaignAudience`, com a frase). Depois de sair, as
 * contagens do envio. Nunca um email de um destinatario.
 */
#[Name('campaign_get')]
#[Title('Ver uma campanha de email')]
#[Description('Uma campanha: tipo, estado, língua ("locale": null é todas, em português), assunto, pré-cabeçalho, secções (o conteúdo, tal como campaign_save_draft o recebe), segmento ("segment") e, num segmento "à medida", a frase que o descreve ("segment_sentence"), os segmentos prontos e os blocos que o tipo aceita ("custom_segment_allowed": se aceita também o segmento "à medida"), as horas (de Lisboa) e, enquanto se pode mexer (rascunho ou agendada), "estimate": quantas pessoas recebem, quantas saltam (sem base, suprimidas) e a frase que o dono vê no backoffice. Se o segmento gravado deixou de servir, "estimate" é null e "audience_error" diz porquê. Depois de sair, "counts" tem os números do envio. "stats": pessoas que clicaram, cliques, compras atribuídas e receita em cêntimos ("click_tracking": se a medição de cliques está ligada). Num teste A/B do assunto: "subject_b", "ab_share" (% que recebe o teste) e "ab_wait_hours", e depois de arrancar "ab_test" com os enviados, as pessoas que clicaram e a taxa de cada assunto ("a" e "b") e o vencedor ("winner", depois da decisão). "monthly_warning" (só no tipo newsletter): dias desde a última newsletter, se foram menos de 25. Nunca traz emails de destinatários.')]
#[IsReadOnly]
#[IsIdempotent]
class CampaignGetTool extends StudioTool
{
    use HandlesCampaigns;

    public function __construct(
        private CampaignAudience $audience,
        private NewsletterSender $sender,
        private ClickTracking $tracking,
        private AbTest $abTest,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('O id da campanha (de campaigns_list).'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $request->validate(['id' => ['required', 'integer', 'min:1']]);

        $campaign = $this->findCampaign($request->get('id'));

        if ($campaign === null) {
            return $this->unknownCampaign();
        }

        $type = $campaign->campaignType();
        $editable = $campaign->isEditable();
        $estimate = null;
        $audienceError = null;

        // So enquanto se pode mexer: depois de sair contam as linhas do envio.
        // Um segmento gravado que deixou de servir nao parte a resposta.
        if ($editable) {
            try {
                $estimate = $this->estimate($campaign);
            } catch (ValidationException $e) {
                $audienceError = (string) collect($e->errors())->flatten()->first();
            }
        }

        return Response::structured([
            'id' => $campaign->id,
            'type' => $type,
            'type_label' => CampaignType::label($type),
            'locale' => CampaignLanguage::of($campaign),
            'status' => $campaign->status,
            'editable' => $editable,
            'subject' => $campaign->subject,
            'preheader' => $campaign->preheader,
            // O teste A/B do assunto: o segundo assunto, a percentagem e as horas.
            'subject_b' => $campaign->subject_b,
            'ab_share' => $campaign->hasAbTest() ? $this->abTest->share($campaign) : null,
            'ab_wait_hours' => $campaign->hasAbTest() ? $this->abTest->waitHours($campaign) : null,
            'sections' => $campaign->sections,
            // Uma linha de antes dos segmentos vai a todos (o primeiro).
            'segment' => $campaign->segment ?? ['key' => CampaignType::segments($type)[0]],
            'allowed_segments' => CampaignType::segments($type),
            // O segmento "a medida" (fora de `allowed_segments`): se o tipo o aceita e o que o gravado pede, em portugues.
            'custom_segment_allowed' => CampaignType::allowsCustom($type),
            'segment_sentence' => $this->audience->describe($campaign->segment),
            'allowed_blocks' => CampaignType::blocks($type),
            'scheduled_at' => $this->lisbon($campaign->scheduled_at),
            'cancelled_at' => $this->lisbon($campaign->cancelled_at),
            'started_at' => $this->lisbon($campaign->started_at),
            'finished_at' => $this->lisbon($campaign->finished_at),
            'estimate' => $estimate,
            'audience_error' => $audienceError,
            'monthly_warning' => $editable ? $this->sender->monthlyWarning($campaign) : null,
            'counts' => $editable ? null : $campaign->deliveryCounts(),
            'stats' => MarketingStats::campaign($campaign),
            'ab_test' => $this->abTestResults($campaign),
            'click_tracking' => $this->tracking->enabled(),
        ]);
    }

    /**
     * Os dois assuntos com os enviados, as pessoas que clicaram e a taxa (de
     * 0 a 1) de cada um, e o vencedor depois da decisao. So depois de a
     * campanha arrancar; antes, ou sem segundo assunto, null.
     *
     * @return array<string, mixed>|null
     */
    private function abTestResults(Newsletter $campaign): ?array
    {
        if (! $campaign->hasAbTest() || ! $campaign->hasResults()) {
            return null;
        }

        $results = $this->abTest->results($campaign);

        return [
            'share' => $this->abTest->share($campaign),
            'wait_hours' => $this->abTest->waitHours($campaign),
            'a' => $results[AbTest::VARIANT_A],
            'b' => $results[AbTest::VARIANT_B],
            'winner' => $campaign->ab_winner,
            'decided_at' => $this->lisbon($campaign->ab_decided_at),
        ];
    }

    /**
     * O `estimate` e a frase, como no editor. A hora so numa agendada.
     *
     * @return array{recipients: int, skipped: array{suppressed: int, no_base: int}, sentence: string}
     *
     * @throws ValidationException se o segmento deixou de servir
     */
    private function estimate(Newsletter $campaign): array
    {
        $estimate = $this->audience->estimate($campaign);
        $at = $campaign->status === Newsletter::STATUS_SCHEDULED ? $campaign->scheduled_at?->toImmutable() : null;

        return [...$estimate, 'sentence' => $this->audience->sentence($estimate, $at, CampaignLanguage::of($campaign), $campaign->segment)];
    }
}
