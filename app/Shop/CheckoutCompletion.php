<?php

namespace App\Shop;

use App\Customers\CustomerDirectory;
use App\Email\Locale\MailLocale;
use App\Mail\OrderConfirmationMail;
use App\Marketing\CampaignOrigin;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\OrderService;
use App\Stats\DailyCounter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * A encomenda de uma compra da loja. Nasce uma vez por `checkout`, do retrato
 * congelado no "Pagar", quando o Stripe avisa que o cliente pagou (ou que
 * gerou a referencia Multibanco).
 *
 * A ancora e o proprio `checkout`: ganha o `order_id` na mesma transacao em
 * que a encomenda nasce, e quem chega depois — o mesmo aviso repetido, ou
 * outro aviso da mesma sessao — encontra-a la e nao cria outra.
 *
 * Um pagamento tem sempre encomenda, seja qual for o estado do `checkout`:
 * um expirado tambem, que o cliente pode ter pago a sessao que ja davamos
 * por perdida.
 */
class CheckoutCompletion
{
    /** O bastante para criar uma encomenda; se o processo morrer, o tranco solta-se sozinho. */
    private const LOCK_SECONDS = 30;

    public function __construct(
        private OrderService $orders,
        private CartService $carts,
        private CustomerDirectory $customers,
    ) {}

    /**
     * A encomenda deste `checkout`. Sem `$create`, so a procura. `$paid`: o
     * aviso que a cria ja traz o pagamento (cartao, MB WAY); sem ele (a
     * referencia Multibanco gerada) a encomenda nasce por pagar.
     *
     * @throws RuntimeException quando outro pedido esta a criar a mesma
     *                          encomenda: o aviso falha e o Stripe repete-o
     */
    public function orderFor(Checkout $checkout, bool $create, bool $paid = true): ?Order
    {
        if (! $create) {
            return $checkout->fresh()?->order;
        }

        $lock = Cache::lock("shop-complete:{$checkout->id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new RuntimeException("A encomenda da compra {$checkout->id} já está a ser criada.");
        }

        try {
            $order = $this->orderForLocked($checkout, $paid);
        } catch (Throwable $exception) {
            $lock->release();

            throw $exception;
        }

        // So depois do commit: soltar antes deixava outro pedido ler o
        // checkout ainda sem encomenda (a escrita deste ainda nao se via) e
        // criar a segunda. Se a transacao se desfizer, o afterCommit nao
        // corre: com a cache `database` sem ligacao propria para os trancos
        // (a configuracao de hoje), a linha do tranco foi escrita nessa mesma
        // transacao e desaparece com ela. O prazo so conta com os trancos
        // noutra ligacao.
        DB::afterCommit(fn () => $lock->release());

        return $order;
    }

    private function orderForLocked(Checkout $checkout, bool $paid): ?Order
    {
        // Relido debaixo do tranco: o que o chamador tem pode ser de antes de
        // outro aviso ter criado a encomenda.
        $checkout = Checkout::query()->findOrFail($checkout->id);

        // A ancora e o order_id. Se aponta para uma encomenda que ja nao
        // existe, criar outra era cobrar a mesma compra duas vezes no
        // backoffice: fica no relatorio de erros para alguem ver.
        if ($checkout->order_id !== null) {
            if ($checkout->order === null) {
                report(new RuntimeException("A compra {$checkout->id} aponta para a encomenda {$checkout->order_id}, que já não existe. Nada foi criado."));
            }

            return $checkout->order;
        }

        // Tudo ou nada, mesmo fora da transacao do aviso: a encomenda, a
        // ligacao ao checkout, o carrinho vazio e o email na fila.
        return DB::transaction(fn (): Order => $this->create($checkout, $paid));
    }

    private function create(Checkout $checkout, bool $paid): Order
    {
        $customer = $checkout->customer ?? [];
        // Lido antes de o callback abaixo limpar o checkout.
        $missingCustomer = $checkout->customer === null;

        // Ainda com o retrato inteiro: o callback abaixo apaga-o. Dentro da
        // mesma transacao, por isso uma falha aqui desfaz tudo e o Stripe repete.
        $account = $missingCustomer ? null : $this->account($checkout, $customer, $paid);

        // Lido antes de a encomenda nascer: as que ja la estao.
        $muted = ! $paid && $this->tooManyUnpaidFor((string) ($customer['email'] ?? ''));

        $order = $this->orders->createFromStore([
            'user_id' => $account?->id,
            'customer_name' => (string) ($customer['name'] ?? ''),
            'email' => (string) ($customer['email'] ?? ''),
            'locale' => $checkout->locale,
            'phone' => $customer['phone'] ?? null,
            'nif' => $customer['nif'] ?? null,
            'shipping_address' => $checkout->shipping_address,
            'subtotal_cents' => $checkout->subtotal_cents,
            'shipping_cents' => $checkout->shipping_cents,
            'delivery_method' => $checkout->delivery_method,
            'contact_preference' => $customer['contact_preference'] ?? null,
            'shipping_method_name' => $checkout->delivery_method === Order::DELIVERY_HAND ? Order::HAND_DELIVERY_METHOD_NAME : null,
            'discount_cents' => $checkout->discount_cents,
            'promo_code_id' => $checkout->promo_code_id,
            'promo_code' => $checkout->promo_code,
            'total_cents' => $checkout->total_cents,
            'note' => 'Compra na loja online.',
            'lines' => $checkout->items_snapshot,
            // De onde chegou quem comprou (UTMs), para saber que anuncio vende.
            ...CampaignOrigin::orderColumns($checkout->campaign_origin),
        ], function (Order $order) use ($checkout): void {
            // Os dados pessoais passam a viver na encomenda: o checkout, que
            // fica como rasto dela, deixa de os guardar (a pagina /compra so
            // le as linhas e os totais).
            $checkout->update([
                'order_id' => $order->getKey(),
                'status' => 'completed',
                'customer' => null,
                'shipping_address' => null,
            ]);

            $this->clearLeftovers($checkout);
        });

        // Nao devia acontecer (so se limpam os dados de quem ja nao se paga),
        // mas o pagamento nao depende disso: o dinheiro chegou, por isso a
        // encomenda cria-se — falhar o aviso so fazia o Stripe repeti-lo —,
        // e fica dito, sem dados pessoais, onde ir buscar o cliente.
        if ($missingCustomer) {
            report(new RuntimeException("A compra {$checkout->id} (sessão {$checkout->stripe_session_id}) foi paga sem dados do cliente. A encomenda {$order->order_number} foi criada sem nome, email nem morada."));
            $this->orders->notePayment($order, 'Dados do cliente em falta: confirma-os no pagamento, no Dashboard do Stripe.');
        }

        // O carrinho pode ja ter sido limpo pelo prune: nesse caso nao ha o
        // que esvaziar.
        $cart = Cart::query()->find($checkout->cart_id);

        if ($cart !== null) {
            $this->carts->clear($cart);
        }

        // O Stripe ja tinha avisado que o pagamento falhou (os avisos chegam
        // fora de ordem): por pagar e sem referencia, a encomenda ficava 14
        // dias com o stock e o codigo presos (revisao de seguranca de
        // 2026-12-10). Nasce e cancela-se logo, calada: o cliente nao recebe
        // a confirmacao de uma compra que ja acabou, nem o aviso de cancelada.
        $failed = ! $paid && $checkout->payment_failed_at !== null;

        if ($muted || $failed) {
            $order->forceFill(['mail_muted' => true])->save();
        }

        if ($failed) {
            $this->orders->transitionOrder($order, 'cancelled', null, 'Cancelada logo: o Stripe avisou que o pagamento falhou antes de a encomenda chegar. Stock e código de desconto repostos.');

            return $order->refresh();
        }

        // So aqui, onde a encomenda nasce e fica: o aviso e a pagina de retorno
        // chamam `orderFor` ambos, e o segundo so le a que ja existe. A que
        // nasce cancelada (o pagamento falhou antes) nao conta no funil.
        // A equipa nao conta (bumpFunnel), mas so quando ha sessao: a
        // encomenda criada pelo aviso do Stripe (webhook, sem sessao) nao sabe
        // quem pagou e conta sempre, mesmo que tenha sido alguem da equipa.
        DailyCounter::bumpFunnel(DailyCounter::ORDER);

        // Queued e afterCommit: sai so se a encomenda ficar, uma vez.
        if (filled($order->email) && ! $muted) {
            Mail::to($order->email)->locale(MailLocale::effective(MailLocale::forOrder($order)))->send(new OrderConfirmationMail($order));
        }

        return $order;
    }

    /**
     * A conta de quem comprou sem entrar, quando o pagamento chega depois da
     * encomenda (o Multibanco pago dias depois). Ate la nao ha conta: o email
     * do "Pagar" nao esta provado, e uma encomenda por pagar nao custa nada
     * (revisao de seguranca de 2026-12-10). A escolha de marketing e a que
     * ficou no `checkout`.
     */
    public function attachAccount(Order $order): void
    {
        if ($order->user_id !== null || ! filled($order->email)) {
            return;
        }

        $checkout = Checkout::query()->where('order_id', $order->getKey())->first();

        if ($checkout === null) {
            return;
        }

        $user = $this->customers->forPurchase((string) $order->email, [], $order->locale ?? $checkout->locale);

        if ($user === null) {
            return;
        }

        if ($checkout->marketing_opt_out === true && $user->marketing_opt_out_at === null) {
            $user->forceFill(['marketing_opt_out_at' => now()])->save();
        }

        $order->forceFill(['user_id' => $user->getKey()])->save();
    }

    /**
     * A mesma caixa de correio (PromoCode::inboxOf) ja tem o teto de
     * encomendas da loja por pagar feitas nas ultimas 24 horas
     * (`shop.multibanco.max_unpaid_mails_per_inbox`). O email do "Pagar" nao
     * se prova: sem isto, qualquer um mandava a caixa de um terceiro a
     * confirmacao, o aviso de que a referencia expira e o de cancelada, uma
     * vez por cada Multibanco que gerasse (revisao de seguranca de
     * 2026-12-10). A compra continua; so os emails dela nao saem ate ser
     * paga. Comparado em PHP: sao poucas (as por pagar de um dia).
     */
    private function tooManyUnpaidFor(string $email): bool
    {
        $inbox = PromoCode::inboxOf($email);

        if ($inbox === null) {
            return false;
        }

        $same = Order::query()
            ->where('payment_status', 'pending')
            ->where('created_at', '>=', now()->subDay())
            ->whereIn('id', Checkout::query()->whereNotNull('order_id')->select('order_id'))
            ->pluck('email')
            ->filter(fn (?string $other): bool => PromoCode::inboxOf($other) === $inbox)
            ->count();

        return $same >= (int) config('shop.multibanco.max_unpaid_mails_per_inbox', 2);
    }

    /**
     * O cliente a quem a compra pertence. Quem entrou na conta ao pagar
     * guarda os dados e a escolha de marketing (a caixa desmarcada volta a
     * aceitar ofertas); quem comprou sem entrar so pode recusar, nunca voltar
     * a aceitar: nao se prova que o email e dele. Sem escolha (`null`, um
     * pedido sem a caixa) a conta fica como esta. Equipa ou email ambiguo:
     * sem cliente, a encomenda fica sem conta.
     *
     * Quem comprou sem entrar so ganha conta quando paga (`$paid`; por
     * pagar, CheckoutCompletion::attachAccount quando o pagamento chegar):
     * uma referencia Multibanco gerada com o email de um terceiro criava-lhe
     * uma conta sem ele pedir (revisao de seguranca de 2026-12-10).
     *
     * @param  array<string, mixed>  $customer
     */
    private function account(Checkout $checkout, array $customer, bool $paid): ?User
    {
        $optOut = $checkout->marketing_opt_out;
        $signedIn = $checkout->user_id === null ? null : User::query()->find($checkout->user_id);

        if ($signedIn !== null && ! $signedIn->isStaff()) {
            $this->customers->saveDetails($signedIn, $customer, $checkout->shipping_address ?? []);
            // Recusar guarda a data da primeira recusa; a caixa desmarcada so
            // desfaz uma recusa de antes do "Pagar": o aviso do Stripe pode
            // chegar dias depois (o Multibanco), e uma recusa feita entretanto,
            // pelo link de um email ou na conta, e a mais recente. forceFill:
            // a recusa nao esta no #[Fillable] da conta.
            $refusedAt = $signedIn->marketing_opt_out_at;

            if ($optOut === true && $refusedAt === null) {
                $signedIn->forceFill(['marketing_opt_out_at' => now()])->save();
            } elseif ($optOut === false && $refusedAt?->lessThanOrEqualTo($checkout->created_at)) {
                $signedIn->forceFill(['marketing_opt_out_at' => null])->save();
            }

            return $signedIn;
        }

        if (! $paid) {
            return null;
        }

        $user = $this->customers->forPurchase((string) ($customer['email'] ?? ''), $customer, $checkout->locale);

        if ($user !== null && $optOut === true && $user->marketing_opt_out_at === null) {
            $user->forceFill(['marketing_opt_out_at' => now()])->save();
        }

        return $user;
    }

    /**
     * Os outros checkouts do carrinho sem encomenda sao sobras da mesma
     * tentativa de compra (um "Pagar" repetido): nao ficam com os dados
     * pessoais. So conta o prazo da sessao, nao o `status` (que e o que nos
     * acreditamos): dentro da vida dela o Stripe ainda a pode cobrar, e um
     * pagamento tardio criaria a encomenda a partir do que o checkout guarda,
     * que sem dados nasceria vazia. Sem `expires_at` nunca se abriu sessao.
     */
    private function clearLeftovers(Checkout $paid): void
    {
        if ($paid->cart_id === null) {
            return;
        }

        Checkout::query()
            ->where('cart_id', $paid->cart_id)
            ->whereKeyNot($paid->getKey())
            ->whereNull('order_id')
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '<=', now()))
            ->update(['customer' => null, 'shipping_address' => null]);
    }
}
