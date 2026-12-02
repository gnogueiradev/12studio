<?php

namespace App\Automations;

use App\Mail\OrderRefundedMail;
use App\Models\AutomationRun;
use App\Models\Order;
use Illuminate\Mail\Mailable;

/**
 * O aviso do reembolso (o pagamento reembolsado leva a encomenda a
 * `refunded`), numa encomenda da loja (App\Listeners\TriggerOrderAutomations).
 * Nao varre: so o evento a agenda.
 *
 * Transacional (so passa pela supressao), sem promocao.
 */
class OrderRefundedAutomation extends Automation
{
    public const KEY = 'order_refunded';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Encomenda reembolsada';
    }

    public function description(): string
    {
        return 'Um aviso quando o pagamento de uma encomenda da loja é reembolsado por inteiro.';
    }

    public function templateKeys(): array
    {
        return ['order_refunded'];
    }

    public function stillApplies(AutomationRun $run): bool
    {
        return Order::query()->whereKey($run->subject_id)->where('status', 'refunded')->exists();
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        return $this->inLocale(new OrderRefundedMail(Order::query()->findOrFail($run->subject_id)), $locale);
    }
}
