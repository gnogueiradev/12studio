<?php

namespace App\Jobs;

use App\Marketing\MetaPixel;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Manda a compra paga a Conversions API da Meta (App\Marketing\MetaPixel).
 *
 * Guarda so o id da encomenda: o evento monta-se na hora, e o token fica no
 * .env, nunca na tabela jobs nem nos logs. Os logs levam o numero da
 * encomenda, o event_id e a tentativa; nada do cliente.
 *
 * Uma falha de vez fica so no log: a compra ja esta feita e paga, o que se
 * perde e uma contagem nos anuncios.
 */
class SendMetaPurchase implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    /** @var array<int, int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public int $orderId) {}

    public function handle(): void
    {
        if (! MetaPixel::serverEnabled()) {
            return;
        }

        $order = Order::query()->find($this->orderId);
        $event = $order === null ? null : MetaPixel::purchaseEvent($order);

        if ($order === null || $event === null) {
            Log::info('Meta CAPI: compra sem envio (sem consentimento ou fora da montra).', [
                'order_id' => $this->orderId,
            ]);

            return;
        }

        $context = [
            'order_id' => $order->getKey(),
            'order_number' => $order->order_number,
            'event_id' => $event['event_id'],
            'attempt' => $this->attempts(),
        ];

        Log::info('Meta CAPI: a enviar a compra.', $context);

        // O token vai no corpo e nao no URL: um URL aparece em mensagens de erro.
        $body = ['data' => [$event], 'access_token' => (string) config('services.meta.capi_token')];
        $testCode = config('services.meta.test_event_code');

        if (is_string($testCode) && $testCode !== '') {
            $body['test_event_code'] = $testCode;
        }

        $url = sprintf(
            'https://graph.facebook.com/%s/%s/events',
            (string) config('services.meta.graph_version'),
            (string) MetaPixel::pixelId(),
        );

        try {
            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->asJson()
                ->post($url, $body);
        } catch (ConnectionException $exception) {
            Log::warning('Meta CAPI: sem ligacao, a tentar mais tarde.', [...$context, 'error' => class_basename($exception)]);
            $this->release(60);

            return;
        }

        if ($response->successful()) {
            Log::info('Meta CAPI: compra aceite.', [...$context, 'events_received' => $response->json('events_received')]);

            return;
        }

        // 429 e 5xx: a Meta pode aceitar mais tarde. 4xx: o pedido esta mal
        // (token, pixel, dados), repetir nao muda nada.
        if ($response->status() === 429 || $response->serverError()) {
            Log::warning('Meta CAPI: recusada por agora, a tentar mais tarde.', [...$context, 'status' => $response->status()]);
            $this->release(120);

            return;
        }

        Log::error('Meta CAPI: compra recusada.', [
            ...$context,
            'status' => $response->status(),
            // A mensagem da Meta diz o que esta mal; nao traz os dados enviados.
            'error' => mb_substr((string) $response->json('error.message', ''), 0, 300),
        ]);
    }
}
