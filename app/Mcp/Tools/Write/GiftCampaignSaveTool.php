<?php

namespace App\Mcp\Tools\Write;

use App\Gifts\GiftCampaignService;
use App\Http\Requests\GiftCampaign\SaveGiftCampaignRequest;
use App\Mcp\CurrentToken;
use App\Mcp\FormRequestRunner;
use App\Mcp\Presenters\GiftCampaignPresenter;
use App\Mcp\Support\ConfirmationTokens;
use App\Mcp\Tools\WriteTool;
use App\Models\GiftCampaign;
use App\Models\User;
use App\Support\LisbonTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * Cria ou altera uma campanha de brinde, com o MESMO SaveGiftCampaignRequest
 * do backoffice. Nunca liga nem desliga (isso e o `gift_campaign_set_active`).
 *
 * Mexer numa campanha ligada que ainda nao acabou muda o que os clientes
 * recebem ja ou daqui a nada: ai sao dois passos, como no `automation_enable`.
 * A confirmacao assina exatamente o que se mostrou (campanha, nome, datas,
 * escaloes normalizados, conta e token): outros dados com ela, recusa.
 */
#[Name('gift_campaign_save')]
#[Title('Gravar uma campanha de brinde')]
#[Description('Cria (sem "id") ou altera (com "id") uma campanha de brinde por valor de compra. Não liga nem desliga: uma campanha nova nasce desligada; para ligar usa gift_campaign_set_active. "starts_at" e "ends_at" em hora de Lisboa, "AAAA-MM-DD HH:MM" (o fim é exclusivo). "tiers": 1 a 5 escalões, cada um com "min" (valor mínimo em euros, "40,00") e "variant_ids" (1 a 12 variantes à venda; uma = brinde fixo, várias = o cliente escolhe). Os escalões substituem os que lá estiverem. Numa campanha desligada, ou terminada que continua no passado, grava logo. Numa campanha LIGADA que ainda não acabou, ou que as datas novas voltam a pôr em vigor, são dois passos: 1) Sem "confirmacao": devolve o que ficaria gravado ("would_save"), as variantes que hoje não seriam oferecidas ("unavailable") e uma "confirmacao" — e NÃO grava nada. Mostra isso ao dono. 2) Só se o dono disser claramente que sim, repete a chamada com os MESMOS dados e essa "confirmacao". A confirmação vale uma vez, durante 10 minutos; com outros dados recusa e nada muda. "unavailable" é um aviso, não uma recusa: a disponibilidade muda com o stock.')]
#[IsDestructive(false)]
class GiftCampaignSaveTool extends WriteTool
{
    public const EXPIRED_MESSAGE = 'A confirmação já não vale (expirou, foi usada, ou os dados não são os que o dono viu). Nada mudou. Pede de novo o primeiro passo e mostra ao dono o que fica gravado.';

    private const CONFIRMATION_PURPOSE = 'gift-campaign-save';

    public function __construct(
        private GiftCampaignService $campaigns,
        private FormRequestRunner $runner,
        private ConfirmationTokens $confirmations,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->description('Só para alterar: o id da campanha (de gift_campaigns_list). Sem ele, cria uma nova.'),
            'name' => $schema->string()->required()->description('O nome, só para o dono (até 120 caracteres). O cliente não o vê.'),
            'starts_at' => $schema->string()->required()->description('Início, hora de Lisboa: "AAAA-MM-DD HH:MM".'),
            'ends_at' => $schema->string()->required()->description('Fim (exclusivo), hora de Lisboa: "AAAA-MM-DD HH:MM". Depois do início.'),
            'tiers' => $schema->array()->items($schema->object([
                'min' => $schema->string()->required()->description('Valor mínimo em euros ("40,00"): peças menos o desconto, sem portes.'),
                'variant_ids' => $schema->array()->items($schema->integer())->required()->description('As variantes oferecidas neste escalão (1 a 12).'),
            ]))->required()->description('1 a 5 escalões, cada um com um mínimo diferente. Substituem os que lá estiverem.'),
            'confirmacao' => $schema->string()->description('Só no segundo passo, numa campanha ligada: a "confirmacao" da primeira resposta, depois de o dono dizer que sim.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'confirmacao' => ['nullable', 'string', 'max:100'],
        ]);

        $campaign = null;

        if ($request->get('id') !== null) {
            $campaign = GiftCampaign::query()->find((int) $request->get('id'));

            if ($campaign === null) {
                return Response::error('Campanha de brinde desconhecida. Usa gift_campaigns_list para ver os ids.');
            }
        }

        // Sem `is_active`: aqui nao se liga nem desliga, fica como esta.
        $data = $this->runner->resolve(
            SaveGiftCampaignRequest::class,
            Arr::only($request->all(), ['name', 'starts_at', 'ends_at', 'tiers']),
            $user,
            $campaign === null ? [] : ['giftCampaign' => $campaign],
        )->campaignData();

        $after = [
            'name' => $data['name'],
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
            'tiers' => GiftCampaignService::normalizedTiers($data['tiers']),
        ];

        // Ligada e ainda por acabar, OU ligada e a passar a ter um fim no
        // futuro (uma terminada que volta a vigorar): o dono tem de dizer que sim.
        if ($campaign !== null && $campaign->is_active
            && ($campaign->ends_at->isFuture() || LisbonTime::parse($after['ends_at'])->isFuture())) {
            $fingerprint = $this->fingerprint($campaign, $after, $user);
            $confirmation = $request->get('confirmacao');

            if (! is_string($confirmation) || $confirmation === '') {
                return $this->ask($after, $fingerprint);
            }

            if (! $this->confirmations->consume(self::CONFIRMATION_PURPOSE, $confirmation, $fingerprint)) {
                return Response::error(self::EXPIRED_MESSAGE);
            }
        }

        $before = $campaign === null ? null : $this->snapshot($campaign);
        $saved = $this->campaigns->save($data, $campaign);
        $unavailable = $this->campaigns->unavailable($saved);

        $this->changes = [
            'id' => $saved->id,
            'before' => $before,
            'after' => $after,
        ];

        return Response::structured([
            'message' => $campaign === null
                ? 'Campanha de brinde criada, desligada. Para a ligar usa gift_campaign_set_active.'
                : 'Campanha de brinde gravada.',
            'campaign' => GiftCampaignPresenter::detail($saved, $unavailable, $this->campaigns->deliveredCount($saved)),
            'unavailable' => $unavailable,
        ]);
    }

    /**
     * O primeiro passo numa campanha ligada: o que fica gravado, sem gravar.
     *
     * @param  array{name: string, starts_at: string, ends_at: string, tiers: list<array{min_cents: int, variant_ids: list<int>}>}  $after
     */
    private function ask(array $after, string $fingerprint): ResponseFactory
    {
        $expires = $this->confirmations->expiresAt();

        return Response::structured([
            'message' => 'Nada mudou. Esta campanha está ligada: o que gravares muda o brinde que os clientes recebem. Mostra isto ao dono e só repete a chamada, com os mesmos dados e esta "confirmacao", se ele disser claramente que sim.',
            'would_save' => GiftCampaignPresenter::proposal($after['name'], $after['starts_at'], $after['ends_at'], $after['tiers']),
            'unavailable' => $this->campaigns->unavailableFor($after['tiers']),
            'confirmacao' => $this->confirmations->issue(self::CONFIRMATION_PURPOSE, $fingerprint),
            'expira_em' => $expires->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array{name: string, starts_at: ?string, ends_at: ?string, is_active: bool, tiers: list<array{min_cents: int, variant_ids: list<int>}>}
     */
    private function snapshot(GiftCampaign $campaign): array
    {
        return [
            'name' => $campaign->name,
            'starts_at' => LisbonTime::format($campaign->starts_at),
            'ends_at' => LisbonTime::format($campaign->ends_at),
            'is_active' => $campaign->is_active,
            'tiers' => GiftCampaignService::tiersOf($campaign),
        ];
    }

    /**
     * O que a confirmacao autoriza: esta campanha passa a ter exatamente estes
     * dados, pedido por esta conta com este token.
     *
     * @param  array<string, mixed>  $after
     */
    private function fingerprint(GiftCampaign $campaign, array $after, User $user): string
    {
        return hash('sha256', json_encode([
            'id' => $campaign->id,
            'is_active' => $campaign->is_active,
            ...$after,
            'user' => $user->getKey(),
            'token' => CurrentToken::id($user),
        ], JSON_THROW_ON_ERROR));
    }
}
