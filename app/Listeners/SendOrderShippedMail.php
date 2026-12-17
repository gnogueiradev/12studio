<?php

namespace App\Listeners;

use App\Email\Locale\MailLocale;
use App\Events\OrderStatusChanged;
use App\Mail\OrderShippedMail;
use App\Models\Order;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * O aviso de expedicao, como sempre foi: na fila (o Mailable e queued), a
 * quem tem email. Sem email nao ha aviso (a venda em maos, que nem morada
 * tem); a encomenda avanca na mesma.
 *
 * Corre depois do commit (o evento e `ShouldDispatchAfterCommit`) e nunca
 * lanca para dentro do fluxo da encomenda: uma falha vai ao relatorio de
 * erros, so com o id e a classe (a excecao original pode trazer o email).
 */
class SendOrderShippedMail
{
    public function handle(OrderStatusChanged $event): void
    {
        $order = $event->order;

        if ($event->to !== 'shipped' || ! self::applies($order)) {
            return;
        }

        try {
            Mail::to($order->email)->locale(MailLocale::effective(MailLocale::forOrder($order)))->send(new OrderShippedMail($order));
        } catch (Throwable $exception) {
            report(new RuntimeException("O aviso de expedicao da encomenda #{$order->id} nao seguiu: ".class_basename($exception)));
        }
    }

    /**
     * Se uma encomenda enviada leva o aviso: com email, e nunca na entrega em
     * mao, que nao tem envio nem seguimento. O MCP diz o mesmo ao dono.
     */
    public static function applies(Order $order): bool
    {
        return $order->email !== null && ! $order->isHandDelivery();
    }
}
