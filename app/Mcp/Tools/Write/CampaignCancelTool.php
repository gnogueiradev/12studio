<?php

namespace App\Mcp\Tools\Write;

use App\Mcp\Tools\Concerns\HandlesCampaigns;
use App\Mcp\Tools\WriteTool;
use App\Models\Newsletter;
use App\Models\User;
use App\Newsletter\NewsletterSender;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * O "Cancelar agendamento" do backoffice (`NewsletterSender::cancel`), num so
 * passo: parar uma campanha antes de sair nunca manda um email a ninguem. So
 * uma agendada; a que ja esta a sair nao para. Uma cancelada nao volta a
 * agendar-se, por isso fica marcada como destrutiva.
 */
#[Name('campaign_cancel')]
#[Title('Cancelar uma campanha agendada')]
#[Description('Cancela uma campanha agendada, antes de começar a sair: já não sai. Serve numa agendada (um rascunho não precisa; uma já enviada não para) e num teste A/B do assunto que está a sair: aí para o envio do resto, o que ainda não saiu deixa de sair e o que já saiu fica. Uma campanha normal a sair não para. Uma cancelada não volta a agendar-se: para a mandar mais tarde, cria um rascunho novo com campaign_save_draft.')]
#[IsDestructive]
class CampaignCancelTool extends WriteTool
{
    use HandlesCampaigns;

    public function __construct(private NewsletterSender $sender) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('A campanha agendada (de campaigns_list).'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $request->validate(['id' => ['required', 'integer', 'min:1']]);

        $campaign = $this->findCampaign($request->get('id'));

        if ($campaign === null) {
            return $this->unknownCampaign();
        }

        $before = ['status' => $campaign->status, 'scheduled_at' => $campaign->scheduled_at?->format('Y-m-d H:i')];

        // O estado confirma-se no proprio UPDATE: uma que o agendador
        // arrancou entretanto nao se cancela (e a mensagem diz porque).
        $this->sender->cancel($campaign);

        $this->changes = ['id' => $campaign->id, 'before' => $before, 'after' => ['status' => $campaign->status]];

        return Response::structured([
            'message' => $before['status'] === Newsletter::STATUS_SENDING
                ? 'Envio parado. O resto da audiência já não recebe a campanha; o que já saiu fica.'
                : 'Agendamento cancelado. A campanha já não sai.',
            'id' => $campaign->id,
            'status' => $campaign->status,
        ]);
    }
}
