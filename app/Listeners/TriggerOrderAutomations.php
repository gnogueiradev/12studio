<?php

namespace App\Listeners;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\OrderCancelledAutomation;
use App\Automations\OrderInProductionAutomation;
use App\Automations\OrderRefundedAutomation;
use App\Email\EmailFamily;
use App\Events\OrderItemProductionChanged;
use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Models\PromoCode;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/**
 * As automacoes que nascem de uma mudanca na encomenda: em producao (o
 * primeiro avanco de um item para a impressora, o controlo de qualidade ou
 * pronto, numa encomenda paga: o quadro deixa saltar colunas), cancelada e
 * reembolsada. O `Automations::schedule` so faz algo com a automacao ligada,
 * e a corrida unica por (encomenda, passo 1) da um email por encomenda,
 * venham os eventos que vierem.
 *
 * So encomendas da loja (`website` ou `manual`) com email: as da Etsy,
 * Vinted e Instagram nunca (quem fala com o comprador e o canal).
 *
 * Corre depois do commit e nunca lanca para dentro do fluxo da encomenda:
 * uma falha vai ao relatorio de erros, so com o id e a classe. Os metodos
 * `handle*` registam-se sozinhos (a descoberta de `app/Listeners`).
 */
class TriggerOrderAutomations
{
    private const CHANNELS = ['website', 'manual'];

    /**
     * O percurso de producao de um item (o do `OrderService`), pela ordem.
     * Avancar para qualquer coluna depois da espera e "comecamos"; recuar
     * (o controlo de qualidade chumbou) nao.
     */
    private const PRODUCTION_PIPELINE = ['awaiting_production', 'printing', 'quality_check', 'ready'];

    public function __construct(private readonly Automations $automations) {}

    public function handleStatus(OrderStatusChanged $event): void
    {
        $key = match ($event->to) {
            'cancelled' => OrderCancelledAutomation::KEY,
            'refunded' => OrderRefundedAutomation::KEY,
            default => null,
        };

        if ($key !== null) {
            $this->schedule($key, $event->order);
        }
    }

    public function handleProduction(OrderItemProductionChanged $event): void
    {
        $from = array_search($event->from, self::PRODUCTION_PIPELINE, true);
        $to = array_search($event->to, self::PRODUCTION_PIPELINE, true);

        if ($from === false || $to === false || $to === 0 || $to <= $from) {
            return;
        }

        try {
            $order = Order::query()->find($event->item->order_id);
        } catch (Throwable $exception) {
            report(new RuntimeException("Automacao em producao: a encomenda do item #{$event->item->id} nao se leu: ".class_basename($exception)));

            return;
        }

        if ($order !== null && $order->hasPayment()) {
            $this->schedule(OrderInProductionAutomation::KEY, $order);
        }
    }

    private function schedule(string $key, Order $order): void
    {
        $email = PromoCode::normalizeEmail($order->email);

        if ($email === null || ! in_array($order->sales_channel, self::CHANNELS, true)) {
            return;
        }

        try {
            $this->automations->schedule(
                $this->automations->get($key),
                new AutomationCandidate('order', $order->id, 1, $email, EmailFamily::TRANSACTIONAL, CarbonImmutable::now()),
            );
        } catch (Throwable $exception) {
            // A excecao original pode trazer o email (a BD): o relatorio de
            // erros vai para o Discord.
            report(new RuntimeException("Automacao {$key}: a encomenda #{$order->id} nao se agendou: ".class_basename($exception)));
        }
    }
}
