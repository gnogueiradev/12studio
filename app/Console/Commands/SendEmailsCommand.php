<?php

namespace App\Console\Commands;

use App\Automations\AutomationSender;
use App\Campaigns\CampaignScheduler;
use App\Newsletter\NewsletterSender;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * A caixa de saida, a cada minuto: primeiro arranca a campanha agendada que
 * venceu (`CampaignScheduler`), depois as automacoes, e a newsletter com o
 * que sobrar, com um so orcamento por minuto (`newsletter.per_minute`, o
 * ritmo do servidor de email).
 *
 * Um email que falhe nunca faz isto falhar: o `OutboxDelivery` apanha tudo.
 * Uma campanha que nao arranca tambem nao: vai ao report() e os envios
 * seguem. O output so leva contagens, porque vai para o Discord se a tarefa
 * falhar.
 */
class SendEmailsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'emails:send';

    /**
     * @var string
     */
    protected $description = 'Arranca as campanhas agendadas e manda os emails das automações e a próxima leva da newsletter';

    public function handle(CampaignScheduler $campaigns, AutomationSender $automations, NewsletterSender $newsletter): int
    {
        try {
            $campaigns->startDue(CarbonImmutable::now());
        } catch (Throwable $exception) {
            report($exception);
        }

        $budget = max(1, (int) config('newsletter.per_minute'));

        $sentAutomations = $automations->sendBatch($budget);
        // Com 0, a newsletter so marca os `unknown` e fecha a que acabou.
        $sentNewsletter = $newsletter->sendBatch(max(0, $budget - $sentAutomations));

        $this->info("Automações: {$sentAutomations}. Newsletter: {$sentNewsletter}.");

        return self::SUCCESS;
    }
}
