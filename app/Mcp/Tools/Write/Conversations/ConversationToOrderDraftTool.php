<?php

namespace App\Mcp\Tools\Write\Conversations;

use App\Mcp\Presenters\ConversationPresenter;
use App\Mcp\Tools\Concerns\FindsConversations;
use App\Mcp\Tools\WriteTool;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[Name('conversation_to_order_draft')]
#[Title('Passar conversa a rascunho de encomenda')]
#[Description('Cria, a partir de uma conversa da montra, um rascunho de encomenda manual com o cliente, o produto, a quantidade, a personalização e (num envio para fora) o carrinho e a morada. Não cria a encomenda nem avisa o cliente: o rascunho acaba-se no backoffice, no link devolvido ("url"). Uma segunda vez devolve o mesmo rascunho.')]
#[IsDestructive(false)]
class ConversationToOrderDraftTool extends WriteTool
{
    use FindsConversations;

    public function __construct(
        private ConversationService $conversations,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return $this->conversationIdSchema($schema);
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $conversation = $this->findConversation($request);

        if ($conversation === null) {
            return Response::error(self::NOT_FOUND);
        }

        try {
            $draft = $this->conversations->toOrderDraft($conversation, $user);
        } catch (HttpExceptionInterface) {
            // O servico so abre o rascunho a quem o criou (abort 404).
            return Response::error("O rascunho desta conversa foi criado por outra pessoa da equipa. Abre-o no backoffice (Encomendas → Rascunhos).");
        }

        $this->changes = ['conversation_id' => $conversation->id, 'after' => ['order_draft_id' => $draft->id]];

        return Response::structured([
            'message' => "Rascunho de encomenda pronto para a conversa {$conversation->reference()}. Acaba-o no backoffice.",
            'order_draft_id' => $draft->id,
            'url' => route('admin.encomendas.rascunhos.edit', $draft),
            'conversation' => ConversationPresenter::summary($conversation->refresh()),
        ]);
    }
}
