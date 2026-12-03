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
     * As compras da loja: as `validOrders` que nasceram da montra (canal
     * `website`, e nao escritas no backoffice), a mesma regra do
     * `Attribution::eligible` e do `MailLocale::forOrder`. E o que conta no
     * segmento "a medida" (uma compra no Etsy ou a mao nao e uma compra da loja).
     *
     * @return Builder<Order>
     */
    public static function shopOrders(): Builder
    {
        return self::validOrders()
            ->where('sales_channel', 'website')
            ->whereNull('created_by_user_id');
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
