<?php

namespace App\Console\Commands;

use App\Automations\Automations;
use App\Shop\ShopGate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * O varrimento das automacoes que dependem do tempo (Automations::scan):
 * agenda os emails que ja podem sair, cada um uma so vez. Corre de 10 em 10
 * minutos; quem manda e o `emails:send`.
 *
 * Sem a loja a vender ao publico, sai logo: um carrinho ou uma oferta de uma
 * loja fechada e so ruido na caixa de correio do cliente.
 */
class ScanAutomationsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'automations:scan';

    /**
     * @var string
     */
    protected $description = 'Agenda os emails das automações ligadas que já podem sair';

    public function handle(Automations $automations, ShopGate $gate): int
    {
        if (! $gate->allows(null)) {
            $this->info('Loja fechada: nada a agendar.');

            return self::SUCCESS;
        }

        $scheduled = $automations->scan(CarbonImmutable::now());

        // So contagens: nada de emails no output, que vai para o Discord se
        // a tarefa falhar.
        if ($scheduled === []) {
            $this->info('Nenhuma automação ligada.');

            return self::SUCCESS;
        }

        $this->info('Agendados: '.collect($scheduled)
            ->map(fn (int $count, string $key): string => "{$key}: {$count}")
            ->implode(', ').'.');

        return self::SUCCESS;
    }
}
