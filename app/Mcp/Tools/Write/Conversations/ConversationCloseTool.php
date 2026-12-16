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

#[Name('conversation_close')]
#[Title('Fechar conversa')]
#[Description('Fecha uma conversa da montra (dá-a por tratada). O cliente não é avisado; se voltar a escrever pelo link, a conversa reabre sozinha. Fechada há 24 meses, apaga-se (RGPD).')]
#[IsDestructive(false)]
class ConversationCloseTool extends WriteTool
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

        if ($conversation->status === 'closed') {
            return Response::error("A conversa {$conversation->reference()} já está fechada.");
        }

        $before = $conversation->status;
        $this->conversations->close($conversation);
        $this->changes = ['conversation_id' => $conversation->id, 'before' => ['status' => $before], 'after' => ['status' => 'closed']];

        return Response::structured([
            'message' => "Conversa {$conversation->reference()} fechada.",
            'conversation' => ConversationPresenter::summary($conversation),
        ]);
    }
}
