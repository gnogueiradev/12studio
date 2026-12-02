<?php

namespace App\Automations;

use App\Mail\OrderInProductionMail;
use App\Models\AutomationRun;
use App\Models\Order;
use Illuminate\Mail\Mailable;

/**
 * O aviso de que a encomenda ja esta a ser feita: quando o primeiro item
 * passa para a impressora, numa encomenda paga da loja
 * (App\Listeners\TriggerOrderAutomations). Nao varre: so o evento a agenda,
 * e a corrida unica por (encomenda, passo 1) da um so aviso por encomenda.
 *
 * Transacional (so passa pela supressao), sem promocao.
 */
class OrderInProductionAutomation extends Automation
{
    public const KEY = 'order_in_production';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Encomenda em produção';
    }

    public function description(): string
    {
        return 'Um aviso quando a primeira peça de uma encomenda paga da loja vai para a impressora. Só uma vez por encomenda.';
    }

    public function templateKeys(): array
    {
        return ['order_in_production'];
    }

    /** Nem cancelada nem reembolsada entretanto. */
    public function stillApplies(AutomationRun $run): bool
    {
        $order = Order::query()->find($run->subject_id);

        return $order !== null && ! in_array($order->status, ['cancelled', 'refunded'], true);
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        return $this->inLocale(new OrderInProductionMail(Order::query()->findOrFail($run->subject_id)), $locale);
    }
}
