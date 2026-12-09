<?php

namespace App\Customers;

use App\Marketing\ContactPrivacy;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\CustomerLoginToken;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Apagar a conta de um cliente a pedido dele (RGPD, art. 17.º), como promete a
 * politica de privacidade: "Conta de cliente: enquanto a quiseres".
 *
 * Saem a conta e o que so existe por causa dela: moradas, etiquetas, visitas,
 * passkeys (as quatro em cascata na BD), carrinhos e links de entrada. O rasto
 * de marketing sai pelo `ContactPrivacy::erase`, que deixa a supressao so com
 * o hash para o endereco nao voltar a receber nada.
 *
 * Ficam as encomendas: sao registo fiscal. A BD poe-lhes `user_id` a null
 * (`nullOnDelete`), sem tocar no `updated_at` de que o `orders:anonymize`
 * conta o prazo; o nome, o email e a morada que cada encomenda guarda saem
 * nesse comando, aos 10 anos civis. Ficam tambem as conversas, com o prazo
 * delas (24 meses depois de fechar).
 *
 * Ao contrario do `CustomerService::delete` (so sem encomendas), isto e o
 * pedido da pessoa: nao se desfaz.
 */
class AccountErasure
{
    public function __construct(private readonly ContactPrivacy $privacy) {}

    public function erase(User $customer): void
    {
        if ($customer->isStaff()) {
            throw new InvalidArgumentException('Uma conta da equipa nao se apaga como cliente.');
        }

        $email = PromoCode::normalizeEmail($customer->email);
        $id = $customer->id;

        DB::transaction(function () use ($customer, $email): void {
            if ($email !== null) {
                $this->privacy->erase($email);

                CustomerLoginToken::query()->whereRaw('lower(trim(email)) = ?', [$email])->delete();
            }

            // Os checkouts guardam uma copia do nome, email, telefone, NIF e
            // morada. Os que deram encomenda nunca saem pelo prune, e a
            // encomenda ja tem a sua copia: estes ficam sem a deles. Antes do
            // delete, que poe o `user_id` a null. Escrita direta: o
            // `updated_at` nao mexe.
            Checkout::query()
                ->where(fn ($query) => $query
                    ->where('user_id', $customer->id)
                    ->orWhereIn('order_id', Order::query()->where('user_id', $customer->id)->select('id'))
                    ->when($email !== null, fn ($query) => $query
                        ->orWhereRaw("lower(trim(json_extract(customer, '$.email'))) = ?", [$email])))
                ->toBase()
                ->update(['customer' => null, 'shipping_address' => null]);

            // `carts.user_id` nao tem chave estrangeira; as linhas do carrinho
            // vao em cascata. As corridas sobre a conta podem ter outro email
            // (o da conta mudou depois), por isso tambem pelo sujeito.
            Cart::query()->where('user_id', $customer->id)->delete();
            AutomationRun::query()
                ->where('subject_type', 'user')
                ->where('subject_id', $customer->id)
                ->delete();

            $customer->delete();
        });

        Log::info('Cliente: conta apagada a pedido (RGPD).', [
            'customer_id' => $id,
            'user_id' => Auth::id(),
        ]);
    }
}
