<?php

namespace App\Automations;

use App\Automations\Concerns\ShippedOrders;
use App\Mail\CareTipsMail;
use App\Models\AutomationRun;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;

/**
 * Os cuidados com a peca: entre 3 e 7 dias depois do envio, quando a
 * encomenda ja deve ter chegado, uns conselhos para a peca durar. Uma vez
 * por email, para sempre (a primeira peca): quem ja os teve nao os volta a
 * receber, mesmo com outra encomenda.
 *
 * Familia `customer`, com a saida das ofertas. Sem promocao nenhuma.
 */
class CareTipsAutomation extends Automation
{
    use ShippedOrders;

    public const KEY = 'care_tips';

    /** A janela, em dias depois do envio. */
    private const FROM_DAYS = 3;

    private const UNTIL_DAYS = 7;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Cuidados com a peça';
    }

    public function description(): string
    {
        return 'Uns conselhos para a peça durar, entre 3 e 7 dias depois do envio, a quem comprou na loja sem recusar ofertas. Só uma vez a cada pessoa.';
    }

    public function templateKeys(): array
    {
        return ['care_tips'];
    }

    /** @return list<AutomationCandidate> */
    public function due(CarbonImmutable $now): array
    {
        return $this->shippedCandidates($now, $now->subDays(self::UNTIL_DAYS), $now->subDays(self::FROM_DAYS), null);
    }

    public function stillApplies(AutomationRun $run): bool
    {
        return $this->orderStillPaid($run);
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        return $this->inLocale(new CareTipsMail(Order::query()->findOrFail($run->subject_id), OptOutLink::requiredFor($run, $locale)), $locale);
    }
}
