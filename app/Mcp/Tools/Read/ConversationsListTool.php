<?php

namespace App\Mcp\Tools\Read;

use App\Mcp\Presenters\ConversationPresenter;
use App\Mcp\Tools\Concerns\Paginates;
use App\Mcp\Tools\StudioTool;
use App\Models\Conversation;
use App\Models\User;
use App\Support\SearchText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('conversations_list')]
#[Title('Listar conversas')]
#[Description('As conversas da montra (contacto, interesse num produto, peça personalizada, envio para fora de Portugal), como a caixa de entrada do backoffice: primeiro as abertas (esperam pela loja), depois as respondidas (esperam pelo cliente), depois as fechadas; dentro de cada uma, as mais recentes. "unread" diz as que ninguém leu desde a última mensagem do cliente. O cliente aparece com o nome curto e o email mascarado. Procura pela referência ("#0042") ou pelo assunto, nunca por nome ou email. Ler não marca nada como lido. Para ler as mensagens, usa conversation_get.')]
#[IsReadOnly]
#[IsIdempotent]
class ConversationsListTool extends StudioTool
{
    use Paginates;

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(Conversation::STATUSES)->description('open (espera pela loja), answered (espera pelo cliente) ou closed.'),
            'type' => $schema->string()->enum(Conversation::TYPES)->description('contact, interest, quote (peça personalizada), shipping (envio para fora) ou withdrawal (livre resolução: o cliente desiste da compra).'),
            'search' => $schema->string()->max(50)->description('A referência ("#0042" ou "42") ou parte do assunto.'),
            ...$this->paginationSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', Conversation::STATUSES)],
            'type' => ['nullable', 'in:'.implode(',', Conversation::TYPES)],
            'search' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::PER_PAGE_MAX],
        ]);

        $search = trim((string) ($filters['search'] ?? ''));

        $query = Conversation::query()
            ->when(isset($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(isset($filters['type']), fn (Builder $query) => $query->where('type', $filters['type']))
            ->when($search !== '', function (Builder $query) use ($search): void {
                // So a referencia e o assunto (que a loja gera): procurar por
                // nome ou email confirmava dados que a lista esconde.
                if (preg_match('/^#?0*(\d+)$/', $search, $match) === 1) {
                    $query->whereKey((int) $match[1]);
                } else {
                    SearchText::whereLike($query, 'subject', $search);
                }
            })
            ->orderByRaw("CASE status WHEN 'open' THEN 0 WHEN 'answered' THEN 1 ELSE 2 END")
            ->latest('last_message_at')
            ->latest('id');

        $page = $this->paginate($query, $request);

        return Response::structured([
            'conversations' => collect($page->items())
                ->map(fn (Conversation $conversation): array => ConversationPresenter::summary($conversation))
                ->all(),
            'counts' => [
                'open' => Conversation::query()->where('status', 'open')->count(),
                'answered' => Conversation::query()->where('status', 'answered')->count(),
                'closed' => Conversation::query()->where('status', 'closed')->count(),
                'unread' => Conversation::query()->unread()->count(),
            ],
            'pagination' => $this->pageMeta($page),
        ]);
    }
}
