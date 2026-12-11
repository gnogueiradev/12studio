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
 * As campanhas de brinde por valor de compra, como a pagina "Brindes".
 */
#[Name('gift_campaigns_list')]
#[Title('Listar as campanhas de brinde')]
#[Description('As campanhas de brinde por valor de compra na loja online (acima de X € em peças, o cliente leva um brinde). Cada uma: id, nome, datas em hora de Lisboa ("AAAA-MM-DD HH:MM"; o fim é exclusivo), "state" (off = desligada, scheduled = ligada e por começar, running = em vigor, ended = terminada), "is_active", quantos escalões tem ("tiers") e quantos brindes já seguiram em encomendas pagas ("delivered"). Não são as campanhas de email (essas são campaigns_list). Para os escalões e as variantes, usa gift_campaign_get.')]
#[IsReadOnly]
#[IsIdempotent]
class GiftCampaignsListTool extends StudioTool
{
    public function __construct(
        private GiftCampaignService $campaigns,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $campaigns = GiftCampaign::query()
            ->withCount('tiers')
            ->latest('starts_at')
            ->get()
            ->map(fn (GiftCampaign $campaign): array => GiftCampaignPresenter::row($campaign, $this->campaigns->deliveredCount($campaign)))
            ->all();

        return Response::structured(['campaigns' => $campaigns]);
    }
}
