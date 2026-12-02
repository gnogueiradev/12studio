<?php

namespace App\Mcp\Tools\Write;

use App\Campaigns\CampaignTestSend;
use App\Mcp\CurrentToken;
use App\Mcp\Tools\Concerns\HandlesCampaigns;
use App\Mcp\Tools\WriteTool;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * O "Enviar teste" do backoffice (`CampaignTestSend`), so para o email da
 * conta da chave: o destinatario nunca e um argumento, por isso um modelo
 * enganado nao manda a campanha a quem quiser. Tem um limite proprio, por
 * chave, para nao virar uma forma de encher a caixa do dono.
 */
#[Name('campaign_send_test')]
#[Title('Enviar um teste de uma campanha')]
#[Description('Manda a campanha, com o assunto "[Teste] …", só para o email da conta desta chave (o dono vê-a como os clientes a vão ver). Não envia a mais ninguém, não mexe na campanha nem na lista de destinatários. Até 10 testes por hora por chave.')]
#[IsDestructive(false)]
class CampaignSendTestTool extends WriteTool
{
    use HandlesCampaigns;

    /** Testes por hora, por chave. */
    public const PER_HOUR = 10;

    public function __construct(private CampaignTestSend $testSend) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('A campanha (de campaigns_list).'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $request->validate(['id' => ['required', 'integer', 'min:1']]);

        $campaign = $this->findCampaign($request->get('id'));

        if ($campaign === null) {
            return $this->unknownCampaign();
        }

        $key = 'mcp-campaign-test:'.(CurrentToken::id($user) ?? 'user-'.$user->getKey());

        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            return Response::error('Já foram '.self::PER_HOUR.' testes na última hora com esta chave. Espera um pouco antes de mandar outro.');
        }

        RateLimiter::hit($key, 3600);

        $this->testSend->send($campaign, $user);

        $this->changes = ['id' => $campaign->id, 'test_sent' => true];

        return Response::structured([
            'message' => 'Teste enviado para o email da conta desta chave. Nada mais saiu, e a campanha ficou como estava.',
            'id' => $campaign->id,
            'subject' => CampaignTestSend::SUBJECT_PREFIX.$campaign->subject,
        ]);
    }
}
