<?php

namespace App\Console\Commands;

use App\Automations\AutomationSender;
use App\Newsletter\NewsletterSender;
use Illuminate\Console\Command;

/**
 * A caixa de saida, a cada minuto: primeiro as automacoes, depois a
 * newsletter com o que sobrar, com um so orcamento por minuto
 * (`newsletter.per_minute`, o ritmo do servidor de email).
 *
 * Um email que falhe nunca faz isto falhar: o `OutboxDelivery` apanha tudo.
 * O output so leva contagens, porque vai para o Discord se a tarefa falhar.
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
    protected $description = 'Manda os emails das automações e a próxima leva da newsletter';

    public function handle(AutomationSender $automations, NewsletterSender $newsletter): int
    {
        $budget = max(1, (int) config('newsletter.per_minute'));

        $sentAutomations = $automations->sendBatch($budget);
        // Com 0, a newsletter so marca os `unknown` e fecha a que acabou.
        $sentNewsletter = $newsletter->sendBatch(max(0, $budget - $sentAutomations));

        $this->info("Automações: {$sentAutomations}. Newsletter: {$sentNewsletter}.");

        return self::SUCCESS;
    }
}
