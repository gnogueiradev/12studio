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

#[Name('conversation_reopen')]
#[Title('Reabrir conversa')]
#[Description('Reabre uma conversa fechada: volta a "open" (espera pela loja). O cliente não é avisado.')]
#[IsDestructive(false)]
class ConversationReopenTool extends WriteTool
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

        if ($conversation->status !== 'closed') {
            return Response::error("A conversa {$conversation->reference()} não está fechada.");
        }

        $this->conversations->reopen($conversation);
        $this->changes = ['conversation_id' => $conversation->id, 'before' => ['status' => 'closed'], 'after' => ['status' => 'open']];

        return Response::structured([
            'message' => "Conversa {$conversation->reference()} reaberta.",
            'conversation' => ConversationPresenter::summary($conversation),
        ]);
    }
}
