<?php

namespace App\Campaigns;

use App\Models\Newsletter;
use App\Newsletter\NewsletterSender;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * O arranque das campanhas agendadas, no inicio de cada `emails:send`.
 *
 * Uma de cada vez: com uma a sair, as que venceram esperam pelo minuto
 * seguinte a ela acabar, e arranca a que venceu ha mais tempo. O aviso de
 * servico (`CampaignType::SERVICE`) nao espera: arranca a hora, mesmo com
 * outra a sair. Duas corridas ao mesmo tempo podem ler a mesma agendada, mas
 * o claim atomico do `NewsletterSender::startScheduled` so deixa passar uma;
 * a outra perdeu a corrida, e isso nao e um erro.
 *
 * Nenhuma campanha prende as outras nem sai fora de horas:
 * - atrasada mais de `LATE_AFTER_MINUTES` por culpa propria (o servidor
 *   parado) ja nao arranca sozinha: volta a rascunho, com um aviso, e
 *   passa-se a seguinte. Um aviso de servico nao espera pelas horas de
 *   silencio, e uma campanha de dias atras sairia de noite. A que so espera
 *   por outra a sair nao esta atrasada: com uma a sair, ou uma que acabou ha
 *   menos de `LATE_AFTER_MINUTES`, fica agendada e arranca a seguir;
 * - um erro da propria campanha (um segmento que deixou de servir, uma
 *   `ValidationException` do arranque): volta a rascunho, com um aviso, e
 *   passa-se a seguinte;
 * - o servico de email inapto e de todas: ficam agendadas, nenhuma se tenta
 *   nesta corrida, e o aviso vai no maximo uma vez por hora;
 * - outro erro (a BD): fica agendada, aviso no maximo uma vez por hora, e a
 *   corrida para. Se se repetir, passadas as 2 horas volta a rascunho.
 *
 * Os avisos vao ao report() so com o id, a classe do erro e os nossos textos
 * de validacao (nunca um email).
 */
class CampaignScheduler
{
    /** Atrasada mais do que isto, ja nao arranca sozinha: volta a rascunho. */
    public const LATE_AFTER_MINUTES = 120;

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
        $this->draftTheLate($now);

        // Com uma a sair, so o aviso de servico arranca.
        $onlyService = $this->anyIsSending();
        $tried = [];

        while (($due = $this->nextDue($now, $tried, $onlyService)) !== null) {
            $tried[] = $due->id;

            try {
                // Global: nao vale a pena tentar nenhuma (e nao e culpa desta).
                $this->sender->ensureMailerSendsOnce();
            } catch (ValidationException $exception) {
                $this->reportOnce($due, $exception);

                return null;
            }

            try {
                $this->sender->startScheduled($due, $now);

                return $due->id;
            } catch (Throwable $exception) {
                // Outra corrida arrancou uma entretanto: a vez e dela (o
                // aviso de servico nao espera por ninguem).
                if (! $this->isService($due) && $this->anyIsSending()) {
                    return null;
                }

                // Editada ou cancelada entretanto: passa-se a seguinte.
                if (! $this->isStillDue($due, $now)) {
                    continue;
                }

                if ($exception instanceof ValidationException) {
                    $this->backToDraft($due->id, 'nao arrancou ('.$this->describe($exception).')');

                    continue;
                }

                $this->reportOnce($due, $exception);

                return null;
            }
        }

        return null;
    }

    /**
     * As agendadas que deviam ter arrancado ha mais de LATE_AFTER_MINUTES
     * voltam a rascunho, uma a uma, com um aviso cada.
     */
    private function draftTheLate(CarbonImmutable $now): void
    {
        $late = $this->lateAt($now)->orderBy('scheduled_at')->orderBy('id')->pluck('id');

        foreach ($late as $id) {
            $this->backToDraft((int) $id, 'passou mais de '.intdiv(self::LATE_AFTER_MINUTES, 60).' horas da hora marcada sem arrancar', $now);
        }
    }

    /**
     * As agendadas atrasadas mais de LATE_AFTER_MINUTES em `$now`: a hora
     * marcada e anterior a `$now` menos esse tempo (as datas guardam-se ao
     * segundo).
     *
     * Menos as que so esperam por outra: com uma campanha a sair, ou uma que
     * acabou depois desse limite (esteve a sair durante a espera), a hora
     * conta a partir de quando ficou livre. O aviso de servico nunca espera
     * por outra: o atraso e sempre dele.
     *
     * @return Builder<Newsletter>
     */
    private function lateAt(CarbonImmutable $now): Builder
    {
        $limit = $now->subMinutes(self::LATE_AFTER_MINUTES)->subSecond();
        $stored = $limit->setTimezone((string) config('app.timezone'));

        return Newsletter::query()
            ->dueAt($limit)
            ->where(fn (Builder $query) => $query
                ->where('type', CampaignType::SERVICE)
                ->orWhere(fn (Builder $query) => $query
                    ->whereNotExists(fn ($blocker) => $blocker
                        ->selectRaw('1')
                        ->from('newsletters as blocker')
                        ->where('blocker.status', Newsletter::STATUS_SENDING))
                    ->whereNotExists(fn ($blocker) => $blocker
                        ->selectRaw('1')
                        ->from('newsletters as blocker')
                        ->where('blocker.finished_at', '>', $stored))));
    }

    /**
     * A agendada que venceu ha mais tempo; com `$onlyService`, so avisos de
     * servico.
     *
     * @param  list<int>  $tried
     */
    private function nextDue(CarbonImmutable $now, array $tried, bool $onlyService = false): ?Newsletter
    {
        return Newsletter::query()
            ->dueAt($now)
            ->whereKeyNot($tried)
            ->when($onlyService, fn (Builder $query) => $query->where('type', CampaignType::SERVICE))
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->first();
    }

    private function isService(Newsletter $campaign): bool
    {
        return $campaign->campaignType() === CampaignType::SERVICE;
    }

    private function isStillDue(Newsletter $due, CarbonImmutable $now): bool
    {
        return Newsletter::query()->whereKey($due->id)->dueAt($now)->exists();
    }

    /**
     * Volta a rascunho e perde a hora, so se ainda esta agendada (e, com
     * `$lateAt`, ainda atrasada): quem a mudou entretanto ganha. Avisa uma
     * vez, porque so uma corrida a consegue mudar.
     */
    private function backToDraft(int $id, string $why, ?CarbonImmutable $lateAt = null): void
    {
        $query = $lateAt !== null
            ? $this->lateAt($lateAt)
            : Newsletter::query()->where('status', Newsletter::STATUS_SCHEDULED);

        $reverted = $query->whereKey($id)->update(['status' => Newsletter::STATUS_DRAFT, 'scheduled_at' => null, 'updated_at' => now()]);

        if ($reverted === 1) {
            report(new RuntimeException('A campanha agendada #'.$id.' '.$why.'; voltou a rascunho.'));
        }
    }

    private function reportOnce(Newsletter $due, Throwable $exception): void
    {
        if (! Cache::add("campaigns:start-failed:{$due->id}", true, now()->addMinutes(self::REPORT_EVERY_MINUTES))) {
            return;
        }

        report(new RuntimeException('A campanha agendada #'.$due->id.' nao arrancou ('.$this->describe($exception).').'));
    }

    /**
     * A classe e, numa validacao, o nosso texto (sem emails). As mensagens
     * dos outros erros podem trazer o SQL com os valores: ficam de fora.
     */
    private function describe(Throwable $exception): string
    {
        $detail = $exception instanceof ValidationException
            ? ': '.collect($exception->errors())->flatten()->first()
            : '';

        return class_basename($exception).$detail;
    }

    private function anyIsSending(): bool
    {
        return Newsletter::query()->where('status', Newsletter::STATUS_SENDING)->exists();
    }
}
