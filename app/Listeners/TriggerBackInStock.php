<?php

namespace App\Listeners;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\BackInStockAutomation;
use App\Email\EmailFamily;
use App\Events\VariantRestocked;
use App\Models\StockAlert;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/**
 * A reposicao de uma variante agenda o "voltou ao stock" de cada aviso por
 * servir dessa variante (`BackInStockAutomation`). Com a automacao desligada,
 * ou com a variante fora da montra, nao faz nada e os avisos ficam por servir:
 * o varrimento (`BackInStockAutomation::due`) apanha-os quando a automacao
 * ligar, ou a variante voltar a montra. A corrida unica por aviso da um email
 * por aviso, venha do listener ou do varrimento.
 *
 * Corre depois do commit e nunca lanca para dentro da escrita do stock: uma
 * falha vai ao relatorio de erros, so com o id do aviso e a classe.
 */
class TriggerBackInStock
{
    public function __construct(private readonly Automations $automations) {}

    public function handle(VariantRestocked $event): void
    {
        // Tudo dentro do try: nada daqui volta para o `StockService::increment`,
        // que ainda tem o alerta do Discord e a Etsy por chamar.
        try {
            $this->trigger($event);
        } catch (Throwable $exception) {
            // A excecao original pode trazer um email (a BD): o relatorio de
            // erros vai para o Discord, so com o id da variante e a classe.
            report(new RuntimeException('Automacao '.BackInStockAutomation::KEY.": a reposicao da variante #{$event->variant->getKey()} nao agendou os avisos: ".class_basename($exception)));
        }
    }

    private function trigger(VariantRestocked $event): void
    {
        $key = BackInStockAutomation::KEY;

        if (! $this->automations->enabled($key)) {
            return;
        }

        $variant = $event->variant->fresh(['product']);

        if ($variant === null || ! BackInStockAutomation::available($variant)) {
            return;
        }

        $automation = $this->automations->get($key);

        // No pedido da reposicao, no maximo `SCAN_LIMIT` avisos, os mais
        // antigos: os avisos sao de quem quiser (uma porta publica), e um
        // restock nunca agenda a tabela inteira. O resto fica para o
        // varrimento, 10 minutos depois.
        $limit = $automation instanceof BackInStockAutomation ? $automation::SCAN_LIMIT : BackInStockAutomation::SCAN_LIMIT;
        $alerts = StockAlert::query()->pending()->where('variant_id', $variant->id)->orderBy('id')->limit($limit)->get();

        foreach ($alerts as $alert) {
            try {
                $this->automations->schedule(
                    $automation,
                    new AutomationCandidate(BackInStockAutomation::SUBJECT, $alert->id, BackInStockAutomation::STEP, $alert->email, EmailFamily::REQUEST, CarbonImmutable::now()),
                );
            } catch (Throwable $exception) {
                // Um aviso que falha nao trava os outros.
                report(new RuntimeException("Automacao {$key}: o aviso #{$alert->id} nao se agendou: ".class_basename($exception)));
            }
        }
    }
}
