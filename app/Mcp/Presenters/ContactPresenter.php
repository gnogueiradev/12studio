<?php

namespace App\Mcp\Presenters;

use App\Marketing\ContactKey;
use App\Marketing\ContactProfile;
use App\Marketing\ContactRow;
use App\Mcp\McpFormat;
use App\Models\ContactNote;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;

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
            'name' => McpFormat::untrusted(McpFormat::shortName($row->name)),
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
            'consent' => self::consent($profile->subscription),
            'orders' => $profile->orders->take(self::PROFILE_LIMIT)
                ->map(fn (Order $order): array => [
                    'order_number' => $order->order_number,
                    'created_at' => $order->created_at?->format('Y-m-d H:i'),
                    'total' => McpFormat::money($order->total_cents),
                    'status' => $order->status,
                    'payment_status' => $order->payment_status,
                ])->values()->all(),
            'emails' => $profile->emails->take(self::PROFILE_LIMIT)
                ->map(fn (OutboundEmail $email): array => [
                    'kind' => $email->kind,
                    'family' => $email->family,
                    'status' => $email->status,
                    'skip_reason' => $email->skip_reason,
                    'sent_at' => $email->sent_at?->format('Y-m-d H:i'),
                ])->values()->all(),
            // Texto livre da equipa: pode ter sido copiado de uma mensagem de
            // um cliente, por isso vai embrulhado como o resto.
            'notes' => $profile->notes
                ->map(fn (ContactNote $note): array => [
                    'body' => McpFormat::untrusted($note->body),
                    'author' => McpFormat::shortName($note->author?->name),
                    'created_at' => $note->created_at?->format('Y-m-d H:i'),
                ])->values()->all(),
        ];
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
