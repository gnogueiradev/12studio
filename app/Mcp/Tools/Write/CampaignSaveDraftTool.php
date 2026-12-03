<?php

namespace App\Mcp\Tools\Write;

use App\Campaigns\CampaignLanguage;
use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignType;
use App\Campaigns\CustomSegment;
use App\Http\Requests\Newsletter\SaveNewsletterRequest;
use App\Mcp\FormRequestRunner;
use App\Mcp\Tools\Concerns\HandlesCampaigns;
use App\Mcp\Tools\WriteTool;
use App\Models\Newsletter;
use App\Models\User;
use App\Newsletter\NewsletterSections;
use App\Newsletter\NewsletterSender;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * Cria ou grava o rascunho de uma campanha, com o mesmo pedido do editor do
 * backoffice (`SaveNewsletterRequest`, pelo `FormRequestRunner`): o assunto,
 * o pre-cabecalho, o tipo e o segmento (`CampaignTarget`) e as seccoes
 * (`NewsletterSections`, pelos blocos do tipo). Nada se envia daqui.
 *
 * Como no editor, gravar uma agendada volta-a a rascunho (o que se agendou ja
 * nao e o que la esta): a gravacao e o regresso vao numa so transacao, com o
 * estado relido dentro dela (o padrao do `NewsletterController::update`).
 */
#[Name('campaign_save_draft')]
#[Title('Gravar o rascunho de uma campanha')]
#[Description('Cria (sem "id") ou grava (com "id") o rascunho de uma campanha de email, com as mesmas regras do editor do backoffice. Não envia nada. Manda sempre o conteúdo completo: "subject" (obrigatório, até 150 caracteres), "preheader" (opcional, até 150) e "sections" (a lista toda; [] para vazia). "type" (newsletter, launch, promo, customers, service) e "segment" ({"key": ..., "category_id": ...} ou o "à medida", ver abaixo): sem eles ficam os gravados (numa nova, a newsletter, a todos). "locale": a língua da campanha (uma que a loja tenha ligada: pt, es, en, fr), e então só vai a quem tem essa língua e sai toda nela; null é todas, em português; sem ele fica a gravada. Segmentos: newsletter/launch/promo aceitam all, never_bought, category (com category_id de categories_list) e inactive_90; customers aceita all, category e inactive_90; service só open_orders. Segmento "à medida" (newsletter, launch, promo e customers; o service não): {"key":"custom","match":"all"|"any","rules":[1 a 10 condições]}, onde "all" pede todas as condições e "any" qualquer uma. Filtra sempre dentro de quem o tipo já alcança (inscritos confirmados com o tema, ou a base de clientes): nunca acrescenta ninguém. Cada condição é {"field","op","value"}: bought_category / not_bought_category (value: category_id de categories_list); bought_product / not_bought_product (value: product_id de products_list); orders_count (op gte|lte, value 0 a 1000 compras); total_spent (op gte|lte, value em cêntimos, 0 a 10000000); last_order_days (op within = comprou nos últimos N dias | before = a última compra foi há mais de N dias, value 1 a 3650; quem nunca comprou não entra em nenhum); has_account (value true|false); e, só nos tipos de marketing, subscribed_days (op within|before, value 1 a 3650, desde a confirmação da inscrição) e topic (value: monthly, news, promos ou reminders). Compras são as encomendas pagas, de qualquer canal, nem canceladas nem reembolsadas (a mesma regra dos segmentos prontos). Secções: {"type":"heading","text"}, {"type":"text","html"}, {"type":"image","media_id","alt"}, {"type":"button","label","url"} (url a começar por / ou https://), {"type":"products","product_ids":[1 a 6]}, {"type":"coupon","code","text"} (um código público válido), {"type":"divider"}, {"type":"columns","columns":[2 ou 3 colunas, cada uma com pelo menos "media_id" (imagem da biblioteca), "title" (até 80) ou "text" (até 400, com **negrito**); opcionais "alt" e o botão, que leva "button_label" (até 40) e "button_url" (/ ou https://), os dois]}; o tipo service não aceita coupon nem products. Teste A/B do assunto: "subject_b" (até 150 caracteres) liga-o, e vazio ("") desfaz-o; "ab_share" (10, 20, 30, 40 ou 50, por omissão 20) é a percentagem da audiência que recebe o teste, metade com cada assunto; "ab_wait_hours" (1 a 24, por omissão 4) é a espera pelos cliques antes de o resto da audiência receber o assunto com mais pessoas a clicar. Só com a medição de cliques ligada no backoffice (o MCP não a liga) e com pelo menos 100 pessoas na hora de agendar. Sem estes três ficam os gravados. Uma campanha agendada que mude volta a rascunho e perde a hora: a resposta diz isso ("reverted_to_draft"), e é preciso agendá-la outra vez com campaign_schedule. Uma que já saiu ou foi cancelada não se muda.')]
#[IsDestructive(false)]
class CampaignSaveDraftTool extends WriteTool
{
    use HandlesCampaigns;

    public const NOT_EDITABLE = 'Esta campanha já saiu (ou foi cancelada): já não se muda. Nada mudou.';

    /** Os argumentos que vao para o pedido do editor, e so esses. */
    private const FORM_FIELDS = ['type', 'subject', 'preheader', 'sections', 'segment', 'locale', 'subject_b', 'ab_share', 'ab_wait_hours'];

    public function __construct(
        private FormRequestRunner $forms,
        private NewsletterSender $sender,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->description('A campanha a gravar (de campaigns_list). Sem id, cria um rascunho novo.'),
            'type' => $schema->string()->enum(CampaignType::ALL)->description('O tipo da campanha. Sem ele fica o gravado (numa nova, newsletter).'),
            'subject' => $schema->string()->required()->description('O assunto (até 150 caracteres).'),
            'preheader' => $schema->string()->description('O pré-cabeçalho, o texto que aparece a seguir ao assunto na caixa de entrada (até 150 caracteres).'),
            'sections' => $schema->array()->items($schema->object())->required()->description('As secções do email, pela ordem (até '.NewsletterSections::MAX_SECTIONS.'). Ver a descrição da ferramenta.'),
            'segment' => $schema->object([
                'key' => $schema->string()->enum([
                    CampaignSegment::ALL,
                    CampaignSegment::NEVER_BOUGHT,
                    CampaignSegment::CATEGORY,
                    CampaignSegment::INACTIVE_90,
                    CampaignSegment::OPEN_ORDERS,
                    CampaignSegment::CUSTOM,
                ]),
                'category_id' => $schema->integer()->min(1),
                'match' => $schema->string()->enum([CustomSegment::MATCH_ALL, CustomSegment::MATCH_ANY])->description('Só no "custom": "all" (todas as condições) ou "any" (qualquer uma).'),
                'rules' => $schema->array()->items($schema->object())->description('Só no "custom": de 1 a 10 condições {"field","op","value"}. Ver a descrição da ferramenta.'),
            ])->description('A quem vai. Sem ele fica o gravado, se o tipo não mudou; senão o primeiro do tipo.'),
            'locale' => $schema->string()->nullable()->description('A língua da campanha: uma que a loja tenha ligada (pt, es, en, fr), e então só vai a quem tem essa língua e sai toda nela; null para todos, em português. Sem ele fica a gravada (numa nova, null).'),
            'subject_b' => $schema->string()->nullable()->description('O segundo assunto (até 150 caracteres): liga o teste A/B do assunto. Vazio ou null desfaz o teste. Só com a medição de cliques ligada. Sem ele fica o gravado.'),
            'ab_share' => $schema->integer()->enum([10, 20, 30, 40, 50])->nullable()->description('A percentagem da audiência que recebe o teste: 10, 20, 30, 40 ou 50 (por omissão 20). Sem ele fica a gravada.'),
            'ab_wait_hours' => $schema->integer()->min(1)->max(24)->nullable()->description('As horas de espera pelos cliques antes de decidir o vencedor: 1 a 24 (por omissão 4). Sem ele ficam as gravadas.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $request->validate(['id' => ['nullable', 'integer', 'min:1']]);

        $campaign = null;

        if ($request->get('id') !== null) {
            $campaign = $this->findCampaign($request->get('id'));

            if ($campaign === null) {
                return $this->unknownCampaign();
            }

            if (! $campaign->isEditable()) {
                return Response::error(self::NOT_EDITABLE);
            }
        }

        // O pedido do editor, inteiro: as regras, o `CampaignTarget` e as
        // seccoes pelos blocos do tipo. Sem `type` ou `segment` nos
        // argumentos ficam os gravados, como no editor.
        $attributes = $this->forms->resolve(
            SaveNewsletterRequest::class,
            array_intersect_key($request->all(), array_flip(self::FORM_FIELDS)),
            $user,
            $campaign === null ? [] : ['newsletter' => $campaign],
        )->attributesForModel();

        if ($campaign === null) {
            $created = Newsletter::query()->create([
                ...$attributes,
                'status' => Newsletter::STATUS_DRAFT,
                'created_by' => $user->id,
            ]);

            $this->changes = ['id' => $created->id, 'before' => null, 'after' => $this->summary($created)];

            return $this->saved($created, 'Rascunho criado. Nada foi enviado.', false);
        }

        $before = $this->summary($campaign);

        /** @var array{saved: Newsletter|null, changed: bool, reverted: bool} $result */
        $result = DB::transaction(function () use ($campaign, $attributes): array {
            $fresh = $campaign->fresh();

            // O agendador pode te-la arrancado entretanto: nao se escreve nada.
            if ($fresh === null || ! $fresh->isEditable()) {
                return ['saved' => null, 'changed' => false, 'reverted' => false];
            }

            $fresh->fill($attributes);

            if (! $fresh->isDirty()) {
                return ['saved' => $fresh, 'changed' => false, 'reverted' => false];
            }

            $fresh->save();

            return ['saved' => $fresh, 'changed' => true, 'reverted' => $this->sender->touchedWhileScheduled($fresh)];
        });

        $saved = $result['saved'];

        if ($saved === null) {
            return Response::error(self::NOT_EDITABLE);
        }

        if (! $result['changed']) {
            return $this->saved($saved, 'Igual ao que estava gravado. Nada mudou.', false);
        }

        $this->changes = ['id' => $saved->id, 'before' => $before, 'after' => $this->summary($saved)];

        return $this->saved($saved, $result['reverted']
            ? 'Rascunho guardado. Deixou de estar agendada: agenda outra vez com campaign_schedule quando estiver pronta.'
            : 'Rascunho guardado. Nada foi enviado.', $result['reverted']);
    }

    private function saved(Newsletter $campaign, string $message, bool $reverted): ResponseFactory
    {
        return Response::structured([
            'message' => $message,
            'id' => $campaign->id,
            'status' => $campaign->status,
            'type' => $campaign->campaignType(),
            'segment' => $campaign->segment,
            'locale' => CampaignLanguage::of($campaign),
            'subject_b' => $campaign->subject_b,
            'ab_share' => $campaign->ab_share,
            'ab_wait_hours' => $campaign->ab_wait_hours,
            'reverted_to_draft' => $reverted,
        ]);
    }

    /**
     * O que fica no rasto (o conteudo vai nos argumentos).
     *
     * @return array<string, mixed>
     */
    private function summary(Newsletter $campaign): array
    {
        return [
            'status' => $campaign->status,
            'type' => $campaign->campaignType(),
            'segment' => $campaign->segment,
            'locale' => CampaignLanguage::of($campaign),
            'subject' => $campaign->subject,
            'subject_b' => $campaign->subject_b,
            'ab_share' => $campaign->ab_share,
            'ab_wait_hours' => $campaign->ab_wait_hours,
            'scheduled_at' => $campaign->scheduled_at?->format('Y-m-d H:i'),
        ];
    }
}
