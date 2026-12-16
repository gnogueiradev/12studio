<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Conversation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/**
 * As ferramentas de conversas encontram a conversa pelo id (a referencia
 * "#0042" e o id 42).
 */
trait FindsConversations
{
    public const NOT_FOUND = 'Conversa não encontrada.';

    /**
     * @return array<string, mixed>
     */
    protected function conversationIdSchema(JsonSchema $schema): array
    {
        return [
            'conversation_id' => $schema->integer()->min(1)->required()
                ->description('O id da conversa (de conversations_list; a referência "#0042" é o id 42).'),
        ];
    }

    protected function findConversation(Request $request): ?Conversation
    {
        $data = $request->validate([
            'conversation_id' => ['required', 'integer', 'min:1'],
        ]);

        return Conversation::query()->find((int) $data['conversation_id']);
    }
}
