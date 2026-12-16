<?php

namespace App\Automations\Concerns;

use App\Automations\AutomationCandidate;
use App\Customers\CustomerBase;
use App\Email\EmailFamily;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\PromoCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * A consulta comum das automacoes depois do envio (cuidados com a peca,
 * pedido de opiniao): encomendas pagas, nem canceladas nem reembolsadas, da
 * loja (`website` ou `manual`), com email, nascidas de um checkout com
 * `marketing_opt_out` a `false` (a caixa do passo 1 marcada; num checkout
 * antigo, a "nao quero ofertas" por marcar), de um cliente da `CustomerBase`, e
 * enviadas numa janela. A janela impede que ligar a automacao mande emails
 * de encomendas antigas.
 *
 * O email e o da encomenda, e so conta se for o de um cliente da base (o
 * gate pergunta pelo endereco: outro nunca sairia).
 */
trait ShippedOrders
{
    /**
     * As encomendas enviadas entre `$from` e `$until`, da mais antiga para a
     * mais recente (a primeira de cada email e a que conta).
     *
     * @return Collection<int, Order>
     */
    protected function shippedBetween(CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        return $this->followUpOrders()->whereBetween('shipped_at', [$from, $until])
            ->orderBy('shipped_at')->orderBy('id')->get();
    }

    /** @return Builder<Order> */
    protected function followUpOrders(): Builder
    {
        return Order::query()
            ->where('payment_status', 'paid')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->whereIn('sales_channel', ['website', 'manual'])
            ->whereNotNull('email')
            ->whereExists(fn (QueryBuilder $query) => $query->select(DB::raw(1))
                ->from('checkouts')
                ->whereColumn('checkouts.order_id', 'orders.id')
                ->where('checkouts.marketing_opt_out', false))
            ->whereIn('user_id', CustomerBase::users()->select('users.id'));
    }

    /**
     * Os candidatos (familia `customer`, passo 1) das encomendas enviadas na
     * janela: uma por email, sem os enderecos que ja tiveram uma corrida
     * desta automacao desde `$since` (qualquer corrida, mesmo uma que
     * saltou; `null` e "desde sempre").
     *
     * @return list<AutomationCandidate>
     */
    protected function shippedCandidates(CarbonImmutable $now, CarbonImmutable $from, CarbonImmutable $until, ?CarbonImmutable $since): array
    {
        return $this->followUpCandidates($this->shippedBetween($from, $until), $now, $since);
    }

    /** @param  iterable<Order>  $orders
     * @return list<AutomationCandidate>
     */
    protected function followUpCandidates(iterable $orders, CarbonImmutable $now, ?CarbonImmutable $since): array
    {
        $candidates = [];
        $seen = [];

        foreach ($orders as $order) {
            $email = PromoCode::normalizeEmail($order->email);

            if ($email === null || isset($seen[$email])) {
                continue;
            }

            $seen[$email] = true;

            if (! CustomerBase::includes($email) || $this->hadRunSince($email, $since)) {
                continue;
            }

            $candidates[] = new AutomationCandidate('order', $order->id, 1, $email, EmailFamily::CUSTOMER, $now);
        }

        return $candidates;
    }

    /** Na hora de sair: a encomenda ainda existe, paga, e nem cancelada nem reembolsada. */
    protected function orderStillPaid(AutomationRun $run): bool
    {
        $order = Order::query()->find($run->subject_id);

        return $order !== null
            && $order->payment_status === 'paid'
            && ! in_array($order->status, ['cancelled', 'refunded'], true);
    }

    private function hadRunSince(string $email, ?CarbonImmutable $since): bool
    {
        return AutomationRun::query()
            ->where('automation', $this->key())
            ->where('email', $email)
            ->when($since !== null, fn ($query) => $query->where('created_at', '>=', $since))
            ->exists();
    }
}
