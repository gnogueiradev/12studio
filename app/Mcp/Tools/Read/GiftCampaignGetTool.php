<?php

namespace App\Mcp\Tools\Read;

use App\Gifts\GiftCampaignService;
use App\Mcp\Presenters\GiftCampaignPresenter;
use App\Mcp\Tools\StudioTool;
use App\Models\GiftCampaign;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Uma campanha de brinde: os escaloes e, em cada variante, se hoje seria
 * oferecida (a mesma razao que a montra usa para a por a venda).
 */
#[Name('gift_campaign_get')]
#[Title('Ver uma campanha de brinde')]
#[Description('Uma campanha de brinde: nome, datas (hora de Lisboa, "AAAA-MM-DD HH:MM"), "state", "is_active", "delivered" e os escalões ("tiers"), do mais baixo para o mais alto. Cada escalão: "min" (peças menos o desconto, sem portes, em euros e cêntimos) e as variantes oferecidas, com o produto, a variante e "available": se hoje seria oferecida; quando não, "reason" diz porquê (not_for_sale, sold_out, custom...). Com uma variante o brinde é fixo; com várias o cliente escolhe uma. O cliente leva o brinde do escalão mais alto a que chega.')]
#[IsReadOnly]
#[IsIdempotent]
class GiftCampaignGetTool extends StudioTool
{
    public function __construct(
        private GiftCampaignService $campaigns,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('O id da campanha (de gift_campaigns_list).'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $request->validate(['id' => ['required', 'integer', 'min:1']]);

        $campaign = GiftCampaign::query()->find((int) $request->get('id'));

        if ($campaign === null) {
            return Response::error('Campanha de brinde desconhecida. Usa gift_campaigns_list para ver os ids.');
        }

        return Response::structured(GiftCampaignPresenter::detail(
            $campaign,
            $this->campaigns->unavailable($campaign),
            $this->campaigns->deliveredCount($campaign),
        ));
    }
}
