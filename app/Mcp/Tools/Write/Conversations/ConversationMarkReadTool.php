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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('conversation_mark_read')]
#[Title('Marcar conversa como lida')]
#[Description('Marca uma conversa como lida: sai do "por ler" do backoffice e do contador da barra lateral, como se o dono a tivesse aberto lá. Só quando o dono pedir ou já tiver visto a conversa contigo.')]
#[IsDestructive(false)]
#[IsIdempotent]
class ConversationMarkReadTool extends WriteTool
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

        $this->conversations->markRead($conversation);
        $this->changes = ['conversation_id' => $conversation->id, 'after' => ['read' => true]];

        return Response::structured([
            'message' => "Conversa {$conversation->reference()} marcada como lida.",
            'conversation' => ConversationPresenter::summary($conversation),
        ]);
    }
}
