<?php

namespace App\Customers;

use App\Models\Address;
use App\Models\Order;
use App\Models\User;

/**
 * O que o modal de editar um cliente (`CustomerDialog`) recebe: o formulario
 * preenchido e o historico de encomendas. Serve a lista (`?editar={id}`) e a
 * ficha (`admin.clientes.show`).
 */
final class CustomerEditing
{
    /**
     * @param  User  $customer  um cliente (quem chama ja recusou a equipa)
     * @param  User|null  $viewer  quem esta a ver: so o dono apaga a pedido
     * @return array{customer: array<string, mixed>, orders: list<array<string, mixed>>}
     */
    public static function payload(User $customer, ?User $viewer): array
    {
        $customer->loadMissing(['addresses', 'tags']);

        // Da coleccao, nao do builder: um cliente pode nao ter morada.
        $address = $customer->addresses->first();

        return [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'email' => $customer->email,
                'customerType' => $customer->customer_type,
                'phone' => $customer->phone,
                'nif' => $customer->nif,
                'adminNote' => $customer->admin_note,
                // Nomes e nao ids: o TagInput nunca soube o que e uma chave
                // primaria, e e isso que o torna reutilizavel aqui sem tocar
                // numa linha do componente.
                'tags' => $customer->tags->pluck('name')->all(),
                ...self::addressFields($address),
                'createdAt' => $customer->created_at?->format('Y-m-d'),
                'canDelete' => ! $customer->orders()->exists(),
                // Apagar a pedido do cliente (RGPD) e so do dono, como o
                // apagamento dos contactos.
                'canErase' => $viewer?->isOwner() ?? false,
            ],
            'orders' => array_values($customer->orders()
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (Order $order): array => [
                    'id' => $order->id,
                    'orderNumber' => $order->order_number,
                    'status' => $order->status,
                    'paymentStatus' => $order->payment_status,
                    'salesChannel' => $order->sales_channel,
                    'totalCents' => $order->total_cents,
                    'createdAt' => $order->created_at?->format('Y-m-d'),
                ])
                ->all()),
        ];
    }

    /**
     * Um cliente pode nao ter morada — no backoffice cria-se um cliente so com
     * o nome. O formulario recebe sempre as mesmas chaves, vazias quando nao
     * ha.
     *
     * @return array<string, string|null>
     */
    private static function addressFields(?Address $address): array
    {
        return [
            'line1' => $address?->line1,
            'line2' => $address?->line2,
            'postalCode' => $address?->postal_code,
            'city' => $address?->city,
            'country' => $address === null ? 'PT' : $address->country,
        ];
    }
}
