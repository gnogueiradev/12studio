<?php

namespace App\Console\Commands;

use App\Models\Newsletter;
use App\Newsletter\NewsletterSender;
use Illuminate\Console\Command;

/**
 * Manda a proxima leva da newsletter que esta a sair (NewsletterSender). Corre
 * a cada minuto; sem nenhuma a sair, nao faz nada.
 *
 * Um email que falhe nunca faz isto falhar: o NewsletterSender apanha tudo.
 * O output so leva contagens, porque vai para o Discord se a tarefa falhar.
 */
class SendNewsletterCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'newsletter:send';

    /**
     * @var string
     */
    protected $description = 'Manda a próxima leva da newsletter que está a sair';

    public function handle(NewsletterSender $sender): int
    {
        $newsletter = Newsletter::query()->where('status', Newsletter::STATUS_SENDING)->oldest('id')->first();

        $sender->sendBatch();

        if ($newsletter === null) {
            $this->info('Nenhuma newsletter a sair.');

            return self::SUCCESS;
        }

        $counts = $newsletter->deliveryCounts();
        $this->info("Newsletter #{$newsletter->id}: {$counts['sent']} enviados, {$counts['failed']} falhados, {$counts['unknown']} incertos, {$counts['skipped']} saltados, {$counts['pending']} por enviar.");

        return self::SUCCESS;
    }
}
