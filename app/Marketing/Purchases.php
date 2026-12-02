<?php

namespace App\Marketing;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * As compras que contam para o CRM e para os segmentos das campanhas: a regra
 * unica, para os contactos e os destinatarios nao divergirem.
 */
final class Purchases
{
    /**
     * As encomendas que contam: pagas, nem canceladas nem reembolsadas, com
     * email. As colunas ficam sem prefixo da tabela (`orders`), como sempre
     * se usaram nos contactos.
     *
     * @return Builder<Order>
     */
    public static function validOrders(): Builder
    {
        return Order::query()
            ->where('payment_status', 'paid')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->whereNotNull('email');
    }

    /**
     * O email normalizado, em SQL, para juntar encomendas, inscricoes e
     * contas. O `lower()` do SQLite so trata ASCII (o limite descrito nos
     * `Contacts`).
     *
     * @return literal-string
     */
    public static function emailExpression(): string
    {
        return 'lower(trim(email))';
    }
}
