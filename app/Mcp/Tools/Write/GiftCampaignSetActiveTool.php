<?php

namespace App\Mcp\Tools\Write;

use App\Gifts\GiftCampaignService;
use App\Mcp\CurrentToken;
use App\Mcp\Presenters\GiftCampaignPresenter;
use App\Mcp\Support\ConfirmationTokens;
use App\Mcp\Tools\WriteTool;
use App\Models\GiftCampaign;
use App\Models\User;
use App\Support\LisbonTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * Liga ou desliga uma campanha de brinde. Ligar poe a loja a oferecer pecas
 * sozinha: sempre dois passos, com a confirmacao presa a campanha, as datas,
 * os escaloes, a conta e o token. Desligar so tira e faz-se numa chamada.
 */
#[Name('gift_campaign_set_active')]
#[Title('Ligar ou desligar uma campanha de brinde')]
#[Description('Liga ("active": true) ou desliga ("active": false) uma campanha de brinde. Ligada, a campanha abre e fecha sozinha pelas datas; só uma pode estar ligada em cada momento (se as datas tocarem noutra ligada, recusa e diz qual). Desligar faz-se numa chamada. Ligar funciona em dois passos. 1) Sem "confirmacao": devolve a campanha (datas, escalões, variantes e se hoje seriam oferecidas) e uma "confirmacao" — e NÃO liga nada. Mostra isso ao dono. 2) Só se o dono disser claramente que sim, repete a chamada com o mesmo id, "active": true e essa "confirmacao". A confirmação vale uma vez, durante 10 minutos; se entretanto as datas ou os escalões mudarem, recusa e nada muda: pede de novo o primeiro passo.')]
#[IsDestructive(false)]
class GiftCampaignSetActiveTool extends WriteTool
{
    public const EXPIRED_MESSAGE = 'A confirmação já não vale (expirou, foi usada, ou as datas ou os escalões mudaram entretanto). Nada mudou. Pede de novo o primeiro passo e mostra ao dono o que está em jogo.';

    private const CONFIRMATION_PURPOSE = 'gift-campaign-activate';

    public function __construct(
        private GiftCampaignService $campaigns,
        private ConfirmationTokens $confirmations,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('O id da campanha (de gift_campaigns_list).'),
            'active' => $schema->boolean()->required()->description('true para ligar (dois passos), false para desligar.'),
            'confirmacao' => $schema->string()->description('Só no segundo passo de ligar: a "confirmacao" da primeira resposta, depois de o dono dizer que sim.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'active' => ['required', 'boolean'],
            'confirmacao' => ['nullable', 'string', 'max:100'],
        ]);

        $campaign = GiftCampaign::query()->find((int) $data['id']);

        if ($campaign === null) {
            return Response::error('Campanha de brinde desconhecida. Usa gift_campaigns_list para ver os ids.');
        }

        $active = filter_var($data['active'], FILTER_VALIDATE_BOOLEAN);

        if ($campaign->is_active === $active) {
            return Response::structured([
                'message' => "«{$campaign->name}»: já está ".($active ? 'ligada' : 'desligada').'. Nada mudou.',
                'id' => $campaign->id,
                'is_active' => $active,
            ]);
        }

        if (! $active) {
            $this->campaigns->setActive($campaign, false);
            $this->changes = ['id' => $campaign->id, 'before' => ['is_active' => true], 'after' => ['is_active' => false]];

            return Response::structured([
                'message' => "«{$campaign->name}»: desligada. O carrinho deixa de oferecer o brinde já.",
                'id' => $campaign->id,
                'is_active' => false,
            ]);
        }

        // A sobreposicao recusa ja no primeiro passo: nao vale a pena pedir um sim.
        $other = $this->campaigns->overlapping($campaign->starts_at, $campaign->ends_at, $campaign->id);

        if ($other !== null) {
            return Response::error(GiftCampaignService::overlapMessage($other));
        }

        $tiers = GiftCampaignService::tiersOf($campaign);
        $fingerprint = $this->fingerprint($campaign, $tiers, $user);
        $confirmation = $data['confirmacao'] ?? null;

        if (! is_string($confirmation) || $confirmation === '') {
            return $this->ask($campaign, $fingerprint);
        }

        if (! $this->confirmations->consume(self::CONFIRMATION_PURPOSE, $confirmation, $fingerprint)) {
            return Response::error(self::EXPIRED_MESSAGE);
        }

        $this->campaigns->setActive($campaign, true);
        $this->changes = [
            'id' => $campaign->id,
            'before' => ['is_active' => false],
            'after' => ['is_active' => true, 'tiers' => $tiers],
        ];

        return Response::structured([
            'message' => match ($campaign->refresh()->state()) {
                'running' => "«{$campaign->name}»: ligada e já em vigor.",
                'ended' => "«{$campaign->name}»: ligada, mas as datas já passaram — não oferece nada.",
                default => "«{$campaign->name}»: ligada. Entra em vigor sozinha na data de início.",
            },
            'id' => $campaign->id,
            'is_active' => true,
            'state' => $campaign->state(),
        ]);
    }

    private function ask(GiftCampaign $campaign, string $fingerprint): ResponseFactory
    {
        $expires = $this->confirmations->expiresAt();
        $unavailable = $this->campaigns->unavailable($campaign);

        return Response::structured([
            'message' => 'Nada mudou. Mostra isto ao dono (datas, escalões e brindes; as variantes com "available": false não seriam oferecidas) e só repete a chamada, com o mesmo id, "active": true e esta "confirmacao", se ele disser claramente que sim.',
            'campaign' => GiftCampaignPresenter::detail($campaign, $unavailable, $this->campaigns->deliveredCount($campaign)),
            'unavailable' => $unavailable,
            'confirmacao' => $this->confirmations->issue(self::CONFIRMATION_PURPOSE, $fingerprint),
            'expira_em' => LisbonTime::format($expires),
        ]);
    }

    /**
     * @param  list<array{min_cents: int, variant_ids: list<int>}>  $tiers
     */
    private function fingerprint(GiftCampaign $campaign, array $tiers, User $user): string
    {
        return hash('sha256', json_encode([
            'id' => $campaign->id,
            'starts_at' => $campaign->starts_at->toIso8601String(),
            'ends_at' => $campaign->ends_at->toIso8601String(),
            'tiers' => $tiers,
            'user' => $user->getKey(),
            'token' => CurrentToken::id($user),
        ], JSON_THROW_ON_ERROR));
    }
}
