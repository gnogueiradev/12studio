<?php

namespace App\Mcp\Presenters;

use App\Mcp\McpFormat;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Services\ConversationService;
use Illuminate\Support\Arr;

/**
 * Uma conversa da montra para o Claude. O que o cliente escreveu (mensagens,
 * personalizacao, especificacoes do pedido) vai em <dados_cliente>; o que a
 * equipa escreveu passa pelo `redact`. Nome curto, email mascarado; telefone,
 * morada e IP nunca saem. Dos anexos, so o nome e o tamanho.
 */
final class ConversationPresenter
{
    /** Mensagens mostradas de cada vez (as mais recentes). */
    public const MAX_MESSAGES = 50;

    /** O maximo de uma mensagem (ReplyConversationRequest e o formulario). */
    private const MAX_BODY = 5000;

    /** As especificacoes de uma peca, como em ConversationService::quoteSpecifications. */
    private const DETAIL_KEYS = ['purpose', 'dimensions', 'quantity', 'color', 'material', 'deadline'];

    /**
     * @return array<string, mixed>
     */
    public static function summary(Conversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'reference' => $conversation->reference(),
            'type' => $conversation->type,
            'status' => $conversation->status,
            'subject' => $conversation->subject,
            // O nome e escrito pelo cliente: pode ser um email ou um telefone.
            'customer' => McpFormat::customerName($conversation->name),
            'email' => McpFormat::mask($conversation->email),
            'locale' => $conversation->locale,
            'unread' => $conversation->isUnread(),
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
            'created_at' => $conversation->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(Conversation $conversation): array
    {
        $conversation->load(['product', 'variant.color', 'variant.material']);

        $total = $conversation->messages()->count();
        $messages = $conversation->messages()
            ->with(['attachments', 'user:id,name'])
            ->reorder('id', 'desc')
            ->limit(self::MAX_MESSAGES)
            ->get()
            ->reverse()
            ->values();

        $customer = McpFormat::customerName($conversation->name);

        return self::summary($conversation) + [
            'product' => $conversation->product === null ? null : [
                'id' => $conversation->product->id,
                'name' => $conversation->product->name,
                'variant' => $conversation->variant === null ? null : app(ConversationService::class)->variantLabel($conversation->variant),
            ],
            'quantity' => $conversation->quantity,
            'personalization' => self::untrustedValues($conversation->personalization),
            // So as chaves que o formulario conhece: o pedido guarda o array
            // inteiro, e uma chave inventada chegava ao Claude sem embrulho.
            'details' => $conversation->type === 'shipping'
                ? null
                : self::untrustedValues(Arr::only((array) $conversation->details, self::DETAIL_KEYS)),
            'shipping' => self::shipping($conversation),
            'order_draft_id' => $conversation->order_draft_id,
            'order_id' => $conversation->order_id,
            'messages_total' => $total,
            'messages' => $messages->map(fn (ConversationMessage $message): array => [
                'id' => $message->id,
                'author' => $message->author,
                'author_name' => $message->author === 'customer' ? $customer : ($message->user->name ?? 'Loja'),
                'internal' => (bool) $message->internal,
                // Tambem o da equipa: uma resposta copia muitas vezes o que o
                // cliente escreveu (como as notas no ContactPresenter).
                // Inteiro (ate 5000, o maximo do formulario): uma resposta
                // nao se escreve sobre meio pedido.
                'body' => self::text($message->body, self::MAX_BODY),
                'created_at' => $message->created_at?->toIso8601String(),
                'attachments' => $message->attachments->map(fn (ConversationAttachment $attachment): array => [
                    'name' => self::text($attachment->original_name),
                    'size' => $attachment->size,
                ])->all(),
            ])->all(),
        ];
    }

    /**
     * O pedido de envio para fora: o pais e o carrinho, sem a morada.
     *
     * @return array<string, mixed>|null
     */
    private static function shipping(Conversation $conversation): ?array
    {
        if ($conversation->type !== 'shipping') {
            return null;
        }

        $details = (array) $conversation->details;
        $lines = array_values(array_filter((array) ($details['items'] ?? []), 'is_array'));

        return [
            'country' => (string) ($details['country'] ?? ''),
            'items' => array_map(fn (array $line): array => [
                'name' => (string) ($line['product_name'] ?? ''),
                'variant' => isset($line['variant_label']) ? (string) $line['variant_label'] : null,
                'qty' => (int) ($line['qty'] ?? 1),
                'unit' => McpFormat::money((int) ($line['unit_cents'] ?? 0)),
                'personalization' => self::untrustedValues(is_array($line['personalization'] ?? null) ? $line['personalization'] : null),
            ], $lines),
            'subtotal' => McpFormat::money((int) ($details['subtotal_cents'] ?? 0)),
        ];
    }

    /**
     * @param  array<mixed>|null  $values
     * @return array<string, string|null>|null
     */
    private static function untrustedValues(?array $values): ?array
    {
        if ($values === null || $values === []) {
            return null;
        }

        $clean = [];

        foreach ($values as $key => $value) {
            if (is_scalar($value)) {
                $clean[(string) $key] = self::text((string) $value);
            }
        }

        return $clean === [] ? null : $clean;
    }

    /** Texto livre: sem contactos nem codigos postais, e embrulhado. */
    private static function text(?string $text, int $limit = 1000): ?string
    {
        return McpFormat::untrusted(McpFormat::redact($text), $limit);
    }
}
