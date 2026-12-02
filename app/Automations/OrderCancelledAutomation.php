<?php

namespace App\Automations;

use App\Mail\OrderCancelledMail;
use App\Models\AutomationRun;
use App\Models\Order;
use Illuminate\Mail\Mailable;

/**
 * O aviso de que a encomenda foi cancelada (a mao, pelo MCP ou sozinha, com
 * a referencia Multibanco expirada), numa encomenda da loja
 * (App\Listeners\TriggerOrderAutomations). Nao varre: so o evento a agenda.
 *
 * Transacional (so passa pela supressao), sem promocao.
 */
class OrderCancelledAutomation extends Automation
{
    public const KEY = 'order_cancelled';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Encomenda cancelada';
    }

    public function description(): string
    {
        return 'Um aviso quando uma encomenda da loja é cancelada.';
    }

    public function templateKeys(): array
    {
        return ['order_cancelled'];
    }

    public function stillApplies(AutomationRun $run): bool
    {
        return Order::query()->whereKey($run->subject_id)->where('status', 'cancelled')->exists();
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        return $this->inLocale(new OrderCancelledMail(Order::query()->findOrFail($run->subject_id)), $locale);
    }
}
