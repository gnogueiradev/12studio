<?php

namespace App\Console\Commands;

use App\Automations\Automations;
use App\Automations\RepeatOfferAutomation;
use App\Services\StoreSettings;
use App\Shop\ShopGate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * O varrimento so das ofertas para voltar a comprar e dos lembretes
 * (RepeatOfferAutomation): agenda-os na caixa de saida, e quem os manda e o
 * `emails:send`, pelo gate. Ja nao se agenda: o `automations:scan` cobre-as.
 * Fica para correr a mao. Cada encomenda tem uma so oferta e cada oferta um
 * so lembrete, corra isto as vezes que correr.
 *
 * Com as ofertas desligadas, ou sem a loja a vender ao publico, sai logo: um
 * codigo que nao se pode usar e so ruido na caixa de correio do cliente.
 */
class SendRepeatOffersCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'offers:send';

    /**
     * @var string
     */
    protected $description = 'Agenda as ofertas para voltar a comprar e os lembretes antes de expirarem';

    public function handle(Automations $automations, StoreSettings $settings, ShopGate $gate): int
    {
        if (! $settings->offers()['enabled'] || ! $gate->allows(null)) {
            $this->info('Ofertas desligadas ou loja fechada: nada a mandar.');

            return self::SUCCESS;
        }

        $scheduled = $automations->scanOne(RepeatOfferAutomation::KEY, CarbonImmutable::now());

        // So contagens: nada de emails no output, que vai para o Discord se
        // a tarefa falhar.
        $this->info("Ofertas e lembretes agendados: {$scheduled}.");

        return self::SUCCESS;
    }
}
