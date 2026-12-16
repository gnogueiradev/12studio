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

#[Name('conversation_note')]
#[Title('Nota interna numa conversa')]
#[Description('Guarda uma nota interna numa conversa da montra: fica para a equipa, o cliente nunca a vê nem recebe email, e o estado da conversa não muda. Para responder ao cliente, usa conversation_reply.')]
#[IsDestructive(false)]
class ConversationNoteTool extends WriteTool
{
    use FindsConversations;

    public function __construct(
        private ConversationService $conversations,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->conversationIdSchema($schema),
            'message' => $schema->string()->required()->max(5000)->description('O texto da nota.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $conversation = $this->findConversation($request);

        if ($conversation === null) {
            return Response::error(self::NOT_FOUND);
        }

        $data = $request->validate(['message' => ['required', 'string', 'max:5000']]);

        // No backoffice, escrever uma nota marca a conversa lida (o dono esta
        // a olhar para ela). Aqui nao: uma nota do Claude nao pode tirar uma
        // mensagem do cliente do "por ler".
        $readAt = $conversation->admin_read_at;
        $this->conversations->reply($conversation, $data['message'], $user, internal: true);
        $conversation->forceFill(['admin_read_at' => $readAt])->saveQuietly();
        $this->changes = ['conversation_id' => $conversation->id, 'after' => ['internal_note' => true]];

        return Response::structured([
            'message' => "Nota guardada na conversa {$conversation->reference()}. O cliente não a vê.",
            'conversation' => ConversationPresenter::summary($conversation->refresh()),
        ]);
    }
}
