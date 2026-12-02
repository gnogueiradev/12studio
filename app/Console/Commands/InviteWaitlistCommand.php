<?php

namespace App\Console\Commands;

use App\Models\NewsletterSubscription;
use App\Models\NotifySubscription;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Convida, uma so vez, quem deixou o email na pagina "em breve" a inscrever-se
 * na newsletter. Quem ja tem uma inscricao (confirmada, saida ou pendente de
 * outra origem) nao e convidado. `invited_at` grava-se antes do email sair:
 * um crash a meio nunca convida a mesma pessoa duas vezes.
 *
 * O convite pede os temas da loja (`TOPICS`), sem os lembretes de compras:
 * quem deixou o email na pagina "em breve" nao pediu avisos de um carrinho.
 */
class InviteWaitlistCommand extends Command
{
    /** Os temas que o convite confirma: todos menos `reminders`. */
    private const TOPICS = [NewsletterTopics::MONTHLY, NewsletterTopics::NEWS, NewsletterTopics::PROMOS];

    /**
     * @var string
     */
    protected $signature = 'newsletter:invite-waitlist {--limit=100 : Maximo de convites nesta corrida} {--dry-run : So conta, nao grava nem envia}';

    /**
     * @var string
     */
    protected $description = 'Convida a lista da pagina "em breve" a receber a newsletter (uma vez por email)';

    public function handle(Subscriptions $subscriptions): int
    {
        $limit = max(0, (int) $this->option('limit'));
        $dry = (bool) $this->option('dry-run');

        $invited = 0;

        foreach ($this->eligible()->lazyById() as $entry) {
            if ($invited >= $limit) {
                break;
            }

            if (! $dry) {
                $claimed = NotifySubscription::query()
                    ->whereKey($entry->getKey())
                    ->whereNull('invited_at')
                    ->update(['invited_at' => now()]);

                if ($claimed !== 1) {
                    continue;
                }

                $subscriptions->request($entry->email, NewsletterSubscription::SOURCE_WAITLIST, null, self::TOPICS);
            }

            $invited++;
        }

        // So contagens: nada de emails no output.
        $remaining = $this->eligible()->count() - ($dry ? $invited : 0);

        if ($dry) {
            $this->info("Simulacao: seriam convidados {$invited}.");

            return self::SUCCESS;
        }

        $skipped = NotifySubscription::query()
            ->whereNull('invited_at')
            ->whereIn('email', NewsletterSubscription::query()->select('email'))
            ->count();

        $this->info("Convidados: {$invited}. Saltados: {$skipped}. Por convidar: {$remaining}.");

        return self::SUCCESS;
    }

    /**
     * Ainda sem convite e sem nenhuma inscricao na newsletter (confirmada,
     * saida ou pendente).
     *
     * @return Builder<NotifySubscription>
     */
    private function eligible(): Builder
    {
        return NotifySubscription::query()
            ->whereNull('invited_at')
            ->whereNotIn('email', NewsletterSubscription::query()->select('email'))
            ->orderBy('id');
    }
}
