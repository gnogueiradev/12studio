<?php

namespace App\Mcp\Presenters;

use App\Marketing\Attribution;
use App\Marketing\ContactKey;
use App\Marketing\ContactProfile;
use App\Marketing\ContactRow;
use App\Mcp\McpFormat;
use App\Models\ContactNote;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;

/**
 * Contactos no formato do MCP. O que sai vai para a Anthropic: o email so
 * mascarado, o nome so com o primeiro nome e a inicial (e embrulhado, e texto
 * de fora), e nunca telefone, NIF nem morada.
 */
final class ContactPresenter
{
    /** Quantas encomendas e emails mostra a ficha. */
    public const PROFILE_LIMIT = 20;

    /**
     * @return array<string, mixed>
     */
    public static function row(ContactRow $row): array
    {
        return [
            'key' => ContactKey::encode($row->email),
            'email' => McpFormat::mask($row->email),
            'name' => self::name($row->name),
            'subscribed' => $row->subscribed,
            'in_customer_base' => $row->inCustomerBase,
            'suppression' => $row->suppression,
            'orders_count' => $row->ordersCount,
            'total' => McpFormat::money($row->totalCents),
            'last_order_at' => $row->lastOrderAt?->format('Y-m-d H:i'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function profile(ContactProfile $profile): array
    {
        return [
            'contact' => self::row($profile->row),
            // A lingua guardada (a da inscricao, senao a da conta), ou null.
            'locale' => $profile->locale(),
            'consent' => self::consent($profile->subscription),
            'orders' => $profile->orders->take(self::PROFILE_LIMIT)
                ->map(fn (Order $order): array => [
                    'order_number' => $order->order_number,
                    'created_at' => $order->created_at?->format('Y-m-d H:i'),
                    'total' => McpFormat::money($order->total_cents),
                    'status' => $order->status,
                    'payment_status' => $order->payment_status,
                    // Campanha ou automacao de onde veio a compra: texto da
                    // equipa, embrulhado como o resto.
                    'attribution' => McpFormat::untrusted(Attribution::label($order)),
                ])->values()->all(),
            'emails' => $profile->emails->take(self::PROFILE_LIMIT)
                ->map(fn (OutboundEmail $email): array => [
                    'kind' => $email->kind,
                    'family' => $email->family,
                    'status' => $email->status,
                    'skip_reason' => $email->skip_reason,
                    'sent_at' => $email->sent_at?->format('Y-m-d H:i'),
                    'clicks' => (int) $email->getAttribute('clicks_total'),
                    'clicked_at' => is_string($first = $email->getAttribute('first_clicked_at'))
                        ? CarbonImmutable::parse($first)->format('Y-m-d H:i')
                        : null,
                ])->values()->all(),
            // Texto livre da equipa: pode ter sido copiado de uma mensagem de
            // um cliente, por isso vai embrulhado como o resto.
            'notes' => $profile->notes->take(self::PROFILE_LIMIT)
                ->map(fn (ContactNote $note): array => [
                    'body' => McpFormat::untrusted(self::redact($note->body)),
                    'author' => self::name($note->author?->name),
                    'created_at' => $note->created_at?->format('Y-m-d H:i'),
                ])->values()->all(),
        ];
    }

    /**
     * Nome curto e embrulhado. Um nome que e so um email (acontece) sai
     * mascarado como email, nunca como "primeiro nome". O resto passa pela
     * limpeza das notas antes de encurtar: varios emails ou um telefone como
     * primeira palavra nunca chegam ao modelo.
     */
    private static function name(?string $name): ?string
    {
        $trimmed = trim((string) $name);

        if (preg_match('/^[^\s@]+@[^\s@]+$/u', $trimmed) === 1) {
            return McpFormat::untrusted(McpFormat::mask($trimmed));
        }

        $clean = self::redact($name);

        // Sobrou um endereco que o redact nao apanha (sem dominio de topo):
        // mascarado palavra a palavra, para nenhum sair inteiro.
        if ($clean !== null && str_contains($clean, '@')) {
            $clean = preg_replace_callback('/\S*@\S*/u', fn (array $match): string => (string) McpFormat::mask($match[0]), $clean) ?? '';
        }

        return McpFormat::untrusted(McpFormat::shortName($clean));
    }

    /**
     * Texto livre sem emails nem telefones: a promessa de "so mascarado" tem
     * de valer tambem para o que a equipa escreve nas notas.
     */
    private static function redact(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = preg_replace('/[^\s@<>()]+@[^\s@<>()]+\.[a-z]{2,}/iu', '[email]', $text) ?? '';

        // 9 ou mais digitos e +pais opcional. Entre digitos, ate dois
        // separadores: espacos (tambem o nao separavel), pontos, tracos,
        // barras e parenteses, como em "(+351) 912/345/678".
        return preg_replace('/\+?\d(?:[\s\x{00A0}.\-\/()]{0,2}\d){8,}/u', '[telefone]', $text) ?? '';
    }

    /**
     * A prova do consentimento: de onde veio a inscricao, que versao do texto
     * e quando foi confirmada ou cancelada.
     *
     * @return array<string, mixed>|null
     */
    private static function consent(?NewsletterSubscription $subscription): ?array
    {
        if ($subscription === null) {
            return null;
        }

        return [
            'status' => $subscription->status,
            'source' => $subscription->source,
            'consent_version' => $subscription->consent_version,
            'confirmed_at' => $subscription->confirmed_at?->format('Y-m-d H:i'),
            'unsubscribed_at' => $subscription->unsubscribed_at?->format('Y-m-d H:i'),
        ];
    }
}
