<?php

namespace App\Campaigns;

use App\Models\Newsletter;
use App\Newsletter\NewsletterSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * O arranque das campanhas agendadas, no inicio de cada `emails:send`.
 *
 * Uma de cada vez: com uma a sair, as que venceram esperam pelo minuto
 * seguinte a ela acabar, e arranca a que venceu ha mais tempo. Duas corridas
 * ao mesmo tempo podem ler a mesma agendada, mas o claim atomico do
 * `NewsletterSender::startScheduled` so deixa passar uma; a outra perdeu a
 * corrida, e isso nao e um erro.
 *
 * Um erro a arrancar (o servico de email que nao serve, um segmento que
 * deixou de servir) desfaz a transacao: a campanha fica agendada e volta a
 * tentar no minuto seguinte. Vai ao report() no maximo uma vez por hora por
 * campanha, so com o id e a classe do erro (nunca um email).
 */
class CampaignScheduler
{
    /** Quanto tempo um erro a arrancar a mesma campanha fica sem novo aviso. */
    private const REPORT_EVERY_MINUTES = 60;

    public function __construct(private NewsletterSender $sender) {}

    /**
     * Arranca a agendada mais antiga que ja venceu, se nenhuma estiver a
     * sair. Devolve o id da que arrancou, ou null. So lanca se a propria
     * procura falhar (a BD); um erro a arrancar fica aqui.
     */
    public function startDue(CarbonImmutable $now): ?int
    {
        if ($this->anyIsSending()) {
            return null;
        }

        $due = Newsletter::query()
            ->where('status', Newsletter::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', $this->inAppTimezone($now))
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->first();

        if ($due === null) {
            return null;
        }

        try {
            $this->sender->startScheduled($due, $now);
        } catch (Throwable $exception) {
            // Outra corrida arrancou-a (ou outra campanha) entretanto, ou foi
            // editada ou cancelada: nao ha nada a dizer.
            if ($this->lostTheRace($due, $now)) {
                return null;
            }

            $this->reportOnce($due, $exception);

            return null;
        }

        return $due->id;
    }

    /**
     * Ja nao e uma agendada vencida, ou ha outra a sair: o arranque falhou
     * por o mundo ter mudado, e nao por um erro.
     */
    private function lostTheRace(Newsletter $due, CarbonImmutable $now): bool
    {
        $stillDue = Newsletter::query()
            ->whereKey($due->id)
            ->where('status', Newsletter::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', $this->inAppTimezone($now))
            ->exists();

        return ! $stillDue || $this->anyIsSending();
    }

    private function reportOnce(Newsletter $due, Throwable $exception): void
    {
        if (! Cache::add("campaigns:start-failed:{$due->id}", true, now()->addMinutes(self::REPORT_EVERY_MINUTES))) {
            return;
        }

        // As mensagens de validacao sao textos nossos (sem emails); as
        // outras podem trazer o SQL com os valores, e ficam so pela classe.
        $detail = $exception instanceof ValidationException
            ? ': '.collect($exception->errors())->flatten()->first()
            : '';

        report(new RuntimeException('A campanha agendada #'.$due->id.' nao arrancou ('.class_basename($exception).')'.$detail));
    }

    private function anyIsSending(): bool
    {
        return Newsletter::query()->where('status', Newsletter::STATUS_SENDING)->exists();
    }

    /** As datas guardam-se no fuso da aplicacao (UTC). */
    private function inAppTimezone(CarbonImmutable $moment): CarbonImmutable
    {
        return $moment->setTimezone((string) config('app.timezone'));
    }
}
