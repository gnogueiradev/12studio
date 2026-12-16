<?php

namespace App\Customers;

use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * A base do "cliente", a regra unica (Lei 41/2004, art. 13.º-A n.º 3): um
 * cliente com conta (nunca a equipa) que nao recusou ofertas e tem pelo menos
 * uma encomenda paga, nem cancelada nem reembolsada, nascida de um checkout da
 * loja com `marketing_opt_out` a `false`. Num checkout de hoje, `false` quer
 * dizer que marcou a caixa de novidades, ofertas e lembretes do passo 1
 * (App\Newsletter\CheckoutSignup); num checkout antigo, que nao marcou a
 * antiga caixa "nao quero ofertas" do passo 3. Um `null` (por marcar hoje, ou
 * de antes dessa caixa antiga) e uma encomenda sem checkout (backoffice, link
 * de pagamento) nunca contam. Esta regra nao se reescreve noutro sitio.
 */
class CustomerBase
{
    /**
     * Os clientes da base.
     *
     * @return Builder<User>
     */
    public static function users(): Builder
    {
        return self::constrainUser(User::query())
            ->whereExists(fn (QueryBuilder $query) => $query->select(DB::raw(1))
                ->from('orders')
                ->whereColumn('orders.user_id', 'users.id')
                ->where('orders.payment_status', 'paid')
                ->whereNotIn('orders.status', ['cancelled', 'refunded'])
                ->whereExists(fn (QueryBuilder $checkout) => $checkout->select(DB::raw(1))
                    ->from('checkouts')
                    ->whereColumn('checkouts.order_id', 'orders.id')
                    ->where('checkouts.marketing_opt_out', false)));
    }

    /** Este endereco (normalizado) e de um cliente da base? */
    public static function includes(string $email): bool
    {
        $email = (string) PromoCode::normalizeEmail($email);

        if ($email === '') {
            return false;
        }

        return self::users()
            ->whereRaw('lower(trim(users.email)) = ?', [$email])
            ->exists();
    }

    /**
     * So o filtro do utilizador: cliente (nunca a equipa) que nao recusou
     * ofertas. E o que o `whereHas('user')` das ofertas usa.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function constrainUser(Builder $query): Builder
    {
        return $query->scopes('customers')->whereNull('marketing_opt_out_at');
    }
}
