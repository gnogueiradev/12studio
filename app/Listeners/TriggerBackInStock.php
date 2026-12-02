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
 * ou com a variante fora da montra, nao faz nada e os avisos ficam por servir
 * ate a reposicao seguinte. A corrida unica por aviso da um email por aviso.
 *
 * Corre depois do commit e nunca lanca para dentro da escrita do stock: uma
 * falha vai ao relatorio de erros, so com o id do aviso e a classe.
 */
class TriggerBackInStock
{
    public function __construct(private readonly Automations $automations) {}

    public function handle(VariantRestocked $event): void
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
        $alerts = StockAlert::query()->pending()->where('variant_id', $variant->id)->orderBy('id')->get();

        foreach ($alerts as $alert) {
            try {
                $this->automations->schedule(
                    $automation,
                    new AutomationCandidate(BackInStockAutomation::SUBJECT, $alert->id, BackInStockAutomation::STEP, $alert->email, EmailFamily::REQUEST, CarbonImmutable::now()),
                );
            } catch (Throwable $exception) {
                // A excecao original pode trazer o email (a BD): o relatorio
                // de erros vai para o Discord.
                report(new RuntimeException("Automacao {$key}: o aviso #{$alert->id} nao se agendou: ".class_basename($exception)));
            }
        }
    }
}
