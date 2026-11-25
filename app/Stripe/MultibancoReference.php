<?php

namespace App\Stripe;

use App\Models\Order;
use Throwable;

/**
 * A referencia Multibanco de uma encomenda a espera de pagamento. O Stripe
 * mostra-a numa pagina dele sem caminho de volta para a loja: se o cliente a
 * fecha, so a reencontra se a loja a guardar. Fica na encomenda (nao na cache,
 * que o deploy limpa) e serve o email e a pagina da compra.
 *
 * Nao sao dados pessoais: com ela so se paga a encomenda.
 */
class MultibancoReference
{
    public function __construct(private StripeClient $stripe) {}

    /**
     * A referencia guardada, enquanto ainda se pode pagar. Nao fala com o
     * Stripe: serve paginas que so leem.
     *
     * @return array{entity: string, reference: string, expires_at: int, voucher_url: string|null}|null
     */
    public static function current(Order $order): ?array
    {
        $reference = $order->multibanco_reference;

        if (! is_array($reference) || $order->isPaid() || $reference['expires_at'] <= now()->getTimestamp()) {
            return null;
        }

        return $reference;
    }

    /**
     * A referencia, pedida ao Stripe se ainda nao esta guardada. Nunca falha:
     * sem resposta (ou num pagamento que nao e Multibanco) fica sem ela, e o
     * email e a pagina da compra dizem so que falta pagar.
     *
     * @return array{entity: string, reference: string, expires_at: int, voucher_url: string|null}|null
     */
    public function fetch(Order $order): ?array
    {
        if ($order->isPaid() || $order->stripe_payment_intent_id === null) {
            return null;
        }

        if (($current = self::current($order)) !== null) {
            return $current;
        }

        try {
            $intent = $this->stripe->get("payment_intents/{$order->stripe_payment_intent_id}");
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        $details = $intent['next_action']['multibanco_display_details'] ?? null;

        if (! is_array($details)) {
            return null;
        }

        $entity = $details['entity'] ?? null;
        $number = $details['reference'] ?? null;
        $expiresAt = $details['expires_at'] ?? null;
        $voucher = $details['hosted_voucher_url'] ?? null;

        if (! is_string($entity) || ! is_string($number) || ! is_int($expiresAt)) {
            return null;
        }

        $order->forceFill(['multibanco_reference' => [
            'entity' => $entity,
            'reference' => $number,
            'expires_at' => $expiresAt,
            // So um link do proprio Stripe: o email e a pagina abrem-no.
            'voucher_url' => is_string($voucher) && str_starts_with($voucher, 'https://payments.stripe.com/') ? $voucher : null,
        ]]);

        // Uma base de dados ocupada nao tira a referencia ao email que a
        // pediu: fica por guardar, e a proxima leitura volta a pedi-la.
        try {
            $order->save();
        } catch (Throwable $exception) {
            report($exception);
        }

        return self::current($order);
    }
}
