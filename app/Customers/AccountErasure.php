<?php

namespace App\Customers;

use App\Marketing\ContactPrivacy;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\CustomerLoginToken;
use App\Models\CustomerRegistration;
use App\Models\Order;
use App\Models\OrderDraft;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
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
 * nesse comando, aos 10 anos civis.
 *
 * Saem tambem (revisao de seguranca de 2026-12-10) as conversas com este
 * email que nao deram encomenda, com as mensagens e os anexos (BD e disco
 * `local`), os rascunhos de encomenda manual com este email (nome, NIF,
 * morada no `payload`) e os pedidos de nova password. As conversas que deram
 * encomenda ficam, como a encomenda, com o prazo delas (24 meses).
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

        /** @var list<int> $conversations */
        $conversations = [];
        /** @var list<string> $files */
        $files = [];

        DB::transaction(function () use ($customer, $email, &$conversations, &$files): void {
            if ($email !== null) {
                $this->privacy->erase($email);

                CustomerLoginToken::query()->whereRaw('lower(trim(email)) = ?', [$email])->delete();
                CustomerRegistration::query()->whereRaw('lower(trim(email)) = ?', [$email])->delete();
                DB::table('password_reset_tokens')->whereRaw('lower(trim(email)) = ?', [$email])->delete();

                // As conversas sem encomenda: mensagens, anexos e tokens vao
                // em cascata na BD; os ficheiros saem do disco depois do
                // commit (um rollback nao os traria de volta).
                $conversations = Conversation::query()
                    ->whereRaw('lower(trim(email)) = ?', [$email])
                    ->whereNull('order_id')
                    ->pluck('id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->values()
                    ->all();

                if ($conversations !== []) {
                    $files = ConversationAttachment::query()
                        ->whereIn('conversation_id', $conversations)
                        ->pluck('path')
                        ->map(fn (mixed $path): string => (string) $path)
                        ->values()
                        ->all();

                    Conversation::query()->whereKey($conversations)->delete();
                }

                // Os rascunhos de encomenda manual levam uma copia do nome,
                // NIF e morada no `payload`. A conversa que o criou fica com
                // `order_draft_id` a null (`nullOnDelete`).
                OrderDraft::query()
                    ->whereRaw("lower(trim(json_extract(payload, '$.email'))) = ?", [$email])
                    ->delete();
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

        $disk = Storage::disk('local');

        foreach ($files as $path) {
            $disk->delete($path);
        }

        foreach ($conversations as $conversation) {
            $disk->deleteDirectory("conversations/{$conversation}");
        }

        Log::info('Cliente: conta apagada a pedido (RGPD).', [
            'customer_id' => $id,
            'conversations' => count($conversations),
            'user_id' => Auth::id(),
        ]);
    }
}
