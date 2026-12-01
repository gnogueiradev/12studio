<?php

namespace App\Automations;

use App\Email\GateDecision;
use App\Email\OutboxDelivery;
use App\Models\AutomationRun;
use App\Models\OutboundEmail;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Mail\Mailable;
use InvalidArgumentException;

/**
 * O envio das linhas das automacoes que ja chegaram a hora, uma a uma, pelo
 * `OutboxDelivery` (reserva atomica, gate, `sendNow`). Corre no `emails:send`
 * do agendador, antes da newsletter, e nunca numa fila.
 *
 * Na hora de sair, depois do gate, cada linha volta a perguntar:
 *
 * - a automacao ainda esta ligada (e ainda existe no codigo)? Senao,
 *   `automation_off`;
 * - a corrida ainda existe e o `stillApplies()` diz que sim? Senao (pagou, o
 *   sujeito desapareceu), `no_longer_applies`.
 */
class AutomationSender
{
    public function __construct(
        private OutboxDelivery $delivery,
        private Automations $automations,
    ) {}

    /**
     * Manda ate `$limit` linhas e devolve quantas tratou. Em producao, sem
     * um servidor de email que mande cada email uma so vez, nao manda nada
     * (como a newsletter): as linhas esperam na fila.
     */
    public function sendBatch(int $limit): int
    {
        $this->delivery->markStaleAsUnknown();

        if ($limit <= 0 || ! $this->delivery->mailerSendsOnce()) {
            return 0;
        }

        $ids = OutboundEmail::query()
            ->where('source_type', OutboundEmail::SOURCE_AUTOMATION)
            ->whereNotNull('automation_run_id')
            ->where('status', OutboundEmail::STATUS_QUEUED)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('next_attempt_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $handled = 0;

        foreach ($ids as $id) {
            $handled++;

            $delivered = $this->delivery->deliver(
                (int) $id,
                fn (OutboundEmail $row): ?string => $this->skipReason($row),
                fn (OutboundEmail $row): Mailable => $this->build($row),
                'Automacao',
            );

            if (! $delivered) {
                // Recusa temporaria: o servidor esta em baixo ou no limite.
                // As outras esperam pelo proximo minuto.
                break;
            }
        }

        return $handled;
    }

    /** O motivo para nao sair, ou null. Corre depois do gate. */
    private function skipReason(OutboundEmail $row): ?string
    {
        $run = AutomationRun::query()->find($row->automation_run_id);

        if ($run === null) {
            return GateDecision::REASON_NO_LONGER_APPLIES;
        }

        try {
            $automation = $this->automations->get($run->automation);
        } catch (InvalidArgumentException) {
            // Saiu do codigo: e como estar desligada.
            return GateDecision::REASON_AUTOMATION_OFF;
        }

        if (! $this->automations->enabled($run->automation)) {
            return GateDecision::REASON_AUTOMATION_OFF;
        }

        try {
            return $automation->stillApplies($run) ? null : GateDecision::REASON_NO_LONGER_APPLIES;
        } catch (ModelNotFoundException) {
            return GateDecision::REASON_NO_LONGER_APPLIES;
        }
    }

    private function build(OutboundEmail $row): Mailable
    {
        $run = AutomationRun::query()->findOrFail($row->automation_run_id);

        return $this->automations->get($run->automation)->mail($run);
    }
}
