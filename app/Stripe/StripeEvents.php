<?php

namespace App\Stripe;

use App\Alerts\OrderAlerts;
use App\Email\Locale\MailLocale;
use App\Mail\OrderConfirmationMail;
use App\Mail\OrderPaymentReceivedMail;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\ShippingSwitchOffer;
use App\Services\OrderService;
use App\Shop\CheckoutCompletion;
use App\Shop\ShippingSwitchOffers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * O que cada aviso do Stripe faz a uma encomenda.
 *
 *   checkout.session.completed            pago ja (cartao, MB WAY) → paga;
 *                                         por pagar (Multibanco) → fica a espera
 *   checkout.session.async_payment_succeeded   o Multibanco foi pago → paga
 *   checkout.session.async_payment_failed      nao foi → nota, o link volta a servir e,
 *                                         passada a folga, a encomenda cancela-se
 *   charge.refunded                       reembolso total ou parcial
 *
 * Os portes de uma proposta de envio por CTT (client_reference_id
 * "portes-{id}") tem o seu caminho: pago, passa a encomenda de entrega em mao
 * para CTT uma so vez; fora de tempo, so deixa uma nota (shippingSwitchPaid).
 *
 * Uma compra da loja ainda nao tem encomenda quando o cliente paga: nasce no
 * primeiro destes avisos, do retrato do `checkout` (CheckoutCompletion), e
 * dai em diante e tratada como as outras.
 *
 * Tudo passa pelo OrderService, que e a unica via de escrita de estados: e
 * ele que leva a encomenda paga para producao ou para expedicao, como quando
 * o dono a marca a mao.
 */
class StripeEvents
{
    /** Do tipo de pagamento do Stripe para o payment_method da encomenda. */
    private const METHODS = ['card' => 'card', 'multibanco' => 'multibanco', 'mb_way' => 'mbway'];

    public function __construct(
        private OrderService $orders,
        private StripeClient $stripe,
        private CheckoutCompletion $completion,
        private MultibancoReference $multibanco,
        private OrderAlerts $alerts,
    ) {}

    /**
     * @param  array<string, mixed>  $event
     */
    public function handle(array $event): void
    {
        $object = $event['data']['object'] ?? null;

        if (! is_array($object)) {
            return;
        }

        match ($event['type']) {
            'checkout.session.completed' => $this->sessionCompleted($object),
            'checkout.session.async_payment_succeeded' => $this->sessionPaid($object, late: true),
            'checkout.session.async_payment_failed' => $this->sessionFailed($object),
            'charge.refunded' => $this->refunded($object),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function sessionCompleted(array $session): void
    {
        // Os portes so contam pagos; sem Multibanco nao ha referencia por pagar.
        if ($this->shippingSwitchOfferId($session) !== null && ($session['payment_status'] ?? null) !== 'paid') {
            return;
        }

        if (($session['payment_status'] ?? null) === 'paid') {
            $this->sessionPaid($session);

            return;
        }

        $order = $this->orderOf($session, paid: false);

        if ($order === null || $this->hasRecordedPayment($order)) {
            return;
        }

        // Nasceu agora e ja cancelada: o aviso de que o pagamento falhou
        // chegou primeiro (CheckoutCompletion). Nao ha referencia a guardar.
        if ($order->wasRecentlyCreated && $order->status === 'cancelled') {
            return;
        }

        // Uma referencia Multibanco foi gerada: o cliente ja escolheu como
        // pagar, o dinheiro vem depois. O link mostra "em processamento".
        $order->forceFill([
            'stripe_session_id' => (string) $session['id'],
            'stripe_payment_intent_id' => $this->string($session['payment_intent'] ?? null),
            // Uma referencia vencida de uma tentativa anterior (o link mandado
            // depois de o Multibanco expirar) sai: e de outra sessao, e o
            // cancelamento automatico contava o prazo por ela.
            'multibanco_reference' => MultibancoReference::current($order),
        ])->save();

        $this->orders->notePayment($order, 'Stripe: pagamento iniciado, a aguardar confirmação.');

        // A referencia e um pedido ao Stripe: so depois do commit, como o
        // metodo de pagamento. O email que ja esta na fila tambem a vai
        // buscar, se chegar primeiro.
        DB::afterCommit(fn () => $this->multibanco->fetch($order));
    }

    /**
     * `$late`: o pagamento chegou depois da encomenda (o Multibanco pago dias
     * depois de gerar a referencia), e o cliente so tinha o email de "falta
     * pagar". Recebe outro a dizer que chegou.
     *
     * @param  array<string, mixed>  $session
     */
    private function sessionPaid(array $session, bool $late = false): void
    {
        $offerId = $this->shippingSwitchOfferId($session);

        if ($offerId !== null) {
            $this->shippingSwitchPaid($offerId, $session);

            return;
        }

        $order = $this->orderOf($session);

        if ($order === null) {
            return;
        }

        $intent = $this->string($session['payment_intent'] ?? null);

        if ($this->hasRecordedPayment($order)) {
            $this->paidTwice($order, $intent, (int) ($session['amount_total'] ?? 0));

            return;
        }

        // Quem comprou sem entrar e gerou uma referencia ganha a conta agora,
        // que pagou (revisao de seguranca de 2026-12-10). Antes de a marcar
        // paga: o que reage ao pagamento ja a encontra com conta.
        if (! $order->wasRecentlyCreated && $this->checkoutId($session) !== null) {
            $this->completion->attachAccount($order);
        }

        // Uma encomenda calada (demasiadas por pagar na mesma caixa de
        // correio, CheckoutCompletion) nunca recebeu a confirmacao: paga,
        // volta a falar, e o email do pagamento e a confirmacao.
        $wasMuted = $order->mail_muted;

        $order->forceFill([
            'stripe_session_id' => (string) $session['id'],
            'stripe_payment_intent_id' => $intent,
            'multibanco_reference' => null,
            'mail_muted' => false,
        ])->save();

        // Como pagou (cartao, MB WAY, Multibanco) e um pedido ao Stripe: so
        // depois do commit, para nao prender o SQLite a espera da rede. Se o
        // Stripe nao responder, fica o metodo que ja estava.
        DB::afterCommit(function () use ($order, $intent): void {
            $method = $this->method($intent);

            if ($method !== null) {
                $order->forceFill(['payment_method' => $method])->save();
            }
        });

        $paid = (int) ($session['amount_total'] ?? 0);
        $note = $this->checkoutId($session) !== null ? 'Pago na loja online.' : 'Pago pelo link do Stripe.';

        // Pago e pago: o dinheiro chegou. Mas se a encomenda mudou depois de o
        // cliente abrir o pagamento, o dono tem de o saber.
        if ($paid !== $order->total_cents) {
            $note .= sprintf(' Atenção: foram pagos %s e a encomenda tem %s.', $this->euros($paid), $this->euros($order->total_cents));

            Log::channel('api')->warning('Valor pago no Stripe diferente do total da encomenda.', [
                'order_id' => $order->getKey(),
                'session_id' => $session['id'] ?? null,
                'amount_total' => $paid,
                'total_cents' => $order->total_cents,
            ]);
        }

        // Pagou numa sessao que nao chegou a ser fechada (o Stripe estava em
        // baixo, ou pagou nesse instante). O pipeline nao sai de um estado
        // terminal: alguem tem de reembolsar.
        $closed = in_array($order->status, ['cancelled', 'refunded'], true);

        if ($closed) {
            $note .= ' Atenção: a encomenda já estava fechada. Confirma no Dashboard e reembolsa.';

            Log::channel('api')->warning('Pagamento no Stripe de uma encomenda fechada.', [
                'order_id' => $order->getKey(),
                'session_id' => $session['id'] ?? null,
                'status' => $order->status,
            ]);
        }

        // Pago a mais ou a menos (uma referencia de antes de o total mudar):
        // fica paga, mas nao segue sozinha para producao.
        $this->orders->setPaymentStatus($order, 'paid', null, $note, hold: $paid !== $order->total_cents);

        // So nas compras da loja, e so se a encomenda ja existia: nascida
        // agora, o email de confirmacao que acabou de ir para a fila ja diz
        // que esta paga. Queued e afterCommit, como esse.
        // Nem numa encomenda ja fechada: o dono tem de reembolsar, e "ja
        // estamos a preparar tudo" era mentira.
        if ($late && ! $order->wasRecentlyCreated && ! $closed && $this->checkoutId($session) !== null && filled($order->email)) {
            Mail::to($order->email)->locale(MailLocale::effective(MailLocale::forOrder($order)))->send(
                $wasMuted ? new OrderConfirmationMail($order) : new OrderPaymentReceivedMail($order),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function sessionFailed(array $session): void
    {
        // Uma compra da loja que nunca chegou a ter encomenda continua sem
        // ela: nao houve pagamento nem referencia.
        $order = $this->orderOf($session, create: false);

        if ($order === null) {
            $this->rememberFailure($session);

            return;
        }

        if ($this->hasRecordedPayment($order)) {
            return;
        }

        // Um aviso atrasado de uma sessao antiga nao mexe na que esta em
        // curso (o link mandado depois, com outra referencia por pagar).
        $sessionId = $this->string($session['id'] ?? null);

        if ($order->stripe_session_id !== null && $order->stripe_session_id !== $sessionId) {
            $this->orders->notePayment($order, 'Stripe: uma sessão antiga falhou ou expirou. O pagamento em curso não mudou.');

            return;
        }

        // Nao se cancela ja: o dono pode mandar o link de pagamento. A sessao
        // falhada e esquecida, para o link criar uma nova.
        //
        // A referencia fica, vencida a partir de agora: deixa de se mostrar
        // (MultibancoReference::current) e o orders:cancel-expired-multibanco
        // cancela a encomenda depois da folga. Apaga-la deixava a encomenda
        // na regra de quem nunca teve referencia, 14 dias com o stock e o
        // codigo de desconto presos (verificacao de 2026-11-30).
        $reference = $order->multibanco_reference;
        $now = now()->getTimestamp();

        $order->forceFill([
            'stripe_session_id' => null,
            'stripe_payment_intent_id' => null,
            'multibanco_reference' => is_array($reference)
                ? [...$reference, 'expires_at' => min((int) $reference['expires_at'], $now)]
                : null,
        ])->save();

        $this->orders->notePayment($order, 'Stripe: o pagamento falhou ou expirou. O link de pagamento continua a servir.');
    }

    /**
     * @param  array<string, mixed>  $charge
     */
    private function refunded(array $charge): void
    {
        $intent = $this->string($charge['payment_intent'] ?? null);

        if ($intent === null) {
            return;
        }

        $order = Order::query()->where('stripe_payment_intent_id', $intent)->first();

        if ($order === null) {
            $this->shippingSwitchRefunded($intent, $charge);

            return;
        }

        // O Stripe pode entregar um reembolso parcial depois do reembolso total.
        if ($order->payment_status === 'refunded') {
            return;
        }

        $full = ($charge['refunded'] ?? false) === true
            || (int) ($charge['amount_refunded'] ?? 0) >= (int) ($charge['amount'] ?? PHP_INT_MAX);

        $note = sprintf('Reembolso no Stripe: %s.', $this->euros((int) ($charge['amount_refunded'] ?? 0)));

        try {
            $this->orders->setPaymentStatus($order, $full ? 'refunded' : 'partially_refunded', null, $note);
        } catch (RuntimeException) {
            // Uma encomenda ja reembolsada ou com outra recusa do pipeline: o
            // pagamento ja ficou marcado. Sem isto, o aviso falhava para
            // sempre e o Stripe repetia-o durante tres dias. (Cancelada e
            // depois reembolsada ja passa a "reembolsada" no OrderService.)
            $this->orders->notePayment($order, $note.' A encomenda fica no estado em que estava.');
        }

        // Os portes de uma proposta de envio por CTT foram pagos noutro
        // pagamento: o reembolso da encomenda nao os leva.
        $postage = $full
            ? $order->shippingSwitchOffers()->where('status', ShippingSwitchOffer::PAID)->first()
            : null;

        if ($postage !== null) {
            $this->orders->notePayment($order, sprintf(
                'Atenção: os portes CTT (%s) foram pagos à parte — reembolsa-os também no Stripe.',
                $this->euros($postage->amount_cents),
            ));
        }
    }

    /**
     * O cliente pagou os portes de uma proposta. Tudo debaixo do tranco da
     * proposta e da encomenda, e a regra volta a ver-se la dentro: dois avisos
     * (o `completed` e o `async_payment_succeeded`, ou o mesmo entregue duas
     * vezes) mudam a encomenda uma so vez. Cobra-se e regista-se sempre o valor
     * da proposta, nunca o que o aviso diz.
     *
     * Fora de tempo (proposta retirada ou ja paga por outra sessao, encomenda
     * entregue, cancelada, reembolsada ou ja nao em mao) o dinheiro esta no
     * Stripe e a encomenda fica como estava: so uma nota para o dono
     * reembolsar.
     *
     * @param  array<string, mixed>  $session
     */
    private function shippingSwitchPaid(int $offerId, array $session): void
    {
        $sessionId = $this->string($session['id'] ?? null);
        $intent = $this->string($session['payment_intent'] ?? null);
        $paid = (int) ($session['amount_total'] ?? 0);
        $switched = null;

        DB::transaction(function () use ($offerId, $sessionId, $intent, $paid, &$switched): void {
            $offer = ShippingSwitchOffer::query()->whereKey($offerId)->lockForUpdate()->first();

            if ($offer === null) {
                report(new RuntimeException("Stripe: pagamento de portes da proposta {$offerId}, que não existe. Nada foi alterado."));

                return;
            }

            $order = Order::query()->whereKey($offer->order_id)->lockForUpdate()->first();

            if ($order === null) {
                report(new RuntimeException("Stripe: pagamento de portes da proposta {$offerId}, cuja encomenda não existe. Nada foi alterado."));

                return;
            }

            // O mesmo pagamento outra vez: nada a fazer, nem sequer uma nota.
            if ($offer->status === ShippingSwitchOffer::PAID
                && (($sessionId !== null && $offer->stripe_session_id === $sessionId)
                    || ($intent !== null && $offer->stripe_payment_intent_id === $intent))) {
                return;
            }

            // A mesma regra da pagina, sobre as linhas trancadas.
            if (! ShippingSwitchOffers::payable($offer, $order)) {
                // Um pagamento fora de tempo ja avisado (a mesma sessao, o
                // mesmo aviso por outro caminho) nao repete a nota.
                if ($intent !== null && $offer->stripe_payment_intent_id === $intent) {
                    return;
                }

                // Guarda-se o pagamento na proposta (sem mudar o estado dela)
                // para um reembolso depois ficar ligado a esta encomenda.
                if ($offer->stripe_payment_intent_id === null) {
                    $offer->forceFill(['stripe_payment_intent_id' => $intent])->save();
                }

                $note = sprintf(
                    'Atenção: chegou o pagamento dos portes (%s, %s) a uma proposta que já não estava em aberto. Confirma no Dashboard e reembolsa.',
                    $this->euros($paid),
                    $intent ?? 'sem referência',
                );

                $this->orders->notePayment($order, $note);
                Log::warning($note, ['order' => $order->order_number]);

                return;
            }

            $offer->forceFill([
                'status' => ShippingSwitchOffer::PAID,
                'paid_at' => now(),
                'stripe_session_id' => $sessionId ?? $offer->stripe_session_id,
                'stripe_payment_intent_id' => $intent,
            ])->save();

            // Os portes entram no total e a encomenda passa a seguir como
            // qualquer outra por CTT (o `payment_intent` da encomenda, o da
            // compra, nao se toca). O valor e sempre o da proposta.
            $order->forceFill([
                'delivery_method' => Order::DELIVERY_POST,
                'shipping_cents' => $order->shipping_cents + $offer->amount_cents,
                'total_cents' => $order->total_cents + $offer->amount_cents,
                'shipping_method_name' => 'CTT',
            ])->save();

            $note = sprintf('Portes CTT pagos pelo cliente (%s).', $this->euros($offer->amount_cents));

            if ($paid !== $offer->amount_cents) {
                $note .= sprintf(' Atenção: foram pagos %s e a proposta era de %s.', $this->euros($paid), $this->euros($offer->amount_cents));

                Log::channel('api')->warning('Valor pago no Stripe diferente do da proposta de portes.', [
                    'order_id' => $order->getKey(),
                    'offer_id' => $offer->getKey(),
                    'amount_total' => $paid,
                    'amount_cents' => $offer->amount_cents,
                ]);
            }

            $this->orders->notePayment($order, $note);

            $switched = $order;
        });

        // O aviso no Discord so depois do commit, e so se a encomenda mudou.
        if ($switched instanceof Order) {
            $order = $switched;

            DB::afterCommit(fn () => $this->alerts->shippingSwitchPaid($order));
        }
    }

    /**
     * Reembolsaram os portes no Stripe: so uma nota na encomenda. A encomenda
     * continua paga (o reembolso e de outro pagamento) e a proposta fica como
     * estava.
     *
     * @param  array<string, mixed>  $charge
     */
    private function shippingSwitchRefunded(string $intent, array $charge): void
    {
        $offer = ShippingSwitchOffer::query()->where('stripe_payment_intent_id', $intent)->first();

        if ($offer === null) {
            return;
        }

        $order = $offer->order;

        if ($order === null) {
            return;
        }

        $this->orders->notePayment($order, sprintf(
            'Portes reembolsados no Stripe: %s.',
            $this->euros((int) ($charge['amount_refunded'] ?? 0)),
        ));

        // So o reembolso total muda o que a pagina /portes diz ao cliente.
        $full = ($charge['refunded'] ?? false) === true
            || (int) ($charge['amount_refunded'] ?? 0) >= (int) ($charge['amount'] ?? PHP_INT_MAX);

        if ($full && $offer->refunded_at === null) {
            $offer->update(['refunded_at' => now()]);
        }
    }

    /**
     * O id da proposta de portes de uma sessao, so quando a referencia e a
     * metadata batem certo — como o `checkoutId`.
     *
     * @param  array<string, mixed>  $session
     */
    private function shippingSwitchOfferId(array $session): ?int
    {
        $reference = $this->string($session['client_reference_id'] ?? null);
        $metadata = $session['metadata'] ?? [];
        $id = is_array($metadata) ? ($metadata['shipping_switch_offer_id'] ?? null) : null;

        if (! is_string($id) || ! ctype_digit($id) || $reference !== 'portes-'.$id) {
            return null;
        }

        return (int) $id;
    }

    /**
     * A falha chegou antes da encomenda: os avisos do Stripe podem vir fora
     * de ordem, e o `completed` (referencia gerada) depois do `failed`. Fica
     * no `checkout`, e a encomenda que ainda nasca dele cancela-se logo
     * (CheckoutCompletion; revisao de seguranca de 2026-12-10). So a sessao
     * que o proprio checkout guardou.
     *
     * @param  array<string, mixed>  $session
     */
    private function rememberFailure(array $session): void
    {
        $checkoutId = $this->checkoutId($session);
        $sessionId = $this->string($session['id'] ?? null);

        if ($checkoutId === null || $sessionId === null) {
            return;
        }

        Checkout::query()
            ->whereKey($checkoutId)
            ->where('stripe_session_id', $sessionId)
            ->whereNull('order_id')
            ->whereNull('payment_failed_at')
            ->update(['payment_failed_at' => now()]);
    }

    private function hasRecordedPayment(Order $order): bool
    {
        return in_array($order->payment_status, ['paid', 'partially_refunded', 'refunded'], true);
    }

    /**
     * Chegou um pagamento a uma encomenda que ja estava paga: o dono marcou-a
     * a mao enquanto o cliente pagava pelo link, ou o cliente pagou duas
     * vezes. O dinheiro esta no Stripe e alguem tem de decidir o que fazer
     * com ele — fica no historico e no log.
     */
    private function paidTwice(Order $order, ?string $intent, int $cents): void
    {
        if ($intent !== null && $intent === $order->stripe_payment_intent_id) {
            return;
        }

        $note = sprintf(
            'Atenção: chegou outro pagamento pelo Stripe (%s, %s) a uma encomenda que já estava paga. Confirma no Dashboard e reembolsa se for a mais.',
            $this->euros($cents),
            $intent ?? 'sem referência',
        );

        $this->orders->notePayment($order, $note);
        Log::warning($note, ['order' => $order->order_number]);
    }

    /**
     * A encomenda da sessao: o client_reference_id, confirmado pela metadata
     * que o 12studio la pos. Uma sessao criada a mao no Dashboard nao tem
     * nem uma nem outra, e nao toca em encomenda nenhuma.
     *
     * Ha duas formas. O link de pagamento de uma encomenda leva o id dela
     * ("42" e `order_id`). Uma compra da loja leva o do `checkout`
     * ("checkout-17" e `checkout_id`), e a encomenda vem dele — criada aqui,
     * do retrato, se ainda nao existe e `$create` — desde que a sessao seja
     * a que esse checkout guardou.
     *
     * `$paid`: a encomenda que nasca aqui ja vem paga (CheckoutCompletion).
     *
     * @param  array<string, mixed>  $session
     */
    private function orderOf(array $session, bool $create = true, bool $paid = true): ?Order
    {
        $checkoutId = $this->checkoutId($session);

        if ($checkoutId !== null) {
            $checkout = Checkout::query()->find($checkoutId);
            $sessionId = $this->string($session['id'] ?? null);

            // So a sessao que o proprio checkout guardou lhe da uma encomenda.
            // Um pagamento (ou uma referencia) que nao encontra a sua compra
            // nao toca em nada, mas o dono tem de o ver: ha dinheiro sem
            // encomenda. So os ids, nada do cliente.
            if ($checkout === null || $sessionId === null || $checkout->stripe_session_id !== $sessionId) {
                if ($create) {
                    report(new RuntimeException(sprintf(
                        'Stripe: a sessão %s diz ser do checkout %d, que %s. Nada foi criado.',
                        $sessionId ?? '(sem id)',
                        $checkoutId,
                        $checkout === null ? 'não existe' : 'guardou outra sessão',
                    )));
                }

                return null;
            }

            return $this->completion->orderFor($checkout, $create, $paid);
        }

        $reference = $this->string($session['client_reference_id'] ?? null);
        $metadata = $session['metadata'] ?? [];

        if ($reference === null || ! is_array($metadata) || ($metadata['order_id'] ?? null) !== $reference || ! ctype_digit($reference)) {
            return null;
        }

        return Order::query()->find((int) $reference);
    }

    /**
     * O id do `checkout` de uma sessao da loja, so quando a referencia e a
     * metadata batem certo — com o mesmo rigor do caminho da encomenda.
     *
     * @param  array<string, mixed>  $session
     */
    private function checkoutId(array $session): ?int
    {
        $reference = $this->string($session['client_reference_id'] ?? null);
        $metadata = $session['metadata'] ?? [];
        $id = is_array($metadata) ? ($metadata['checkout_id'] ?? null) : null;

        if (! is_string($id) || ! ctype_digit($id) || $reference !== 'checkout-'.$id) {
            return null;
        }

        return (int) $id;
    }

    /**
     * Como o cliente pagou. So um extra: se o Stripe nao responder, a
     * encomenda fica paga na mesma, com o metodo que tinha.
     */
    private function method(?string $intent): ?string
    {
        if ($intent === null) {
            return null;
        }

        try {
            $paymentIntent = $this->stripe->get("payment_intents/{$intent}", ['expand' => ['latest_charge']]);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        $type = $paymentIntent['latest_charge']['payment_method_details']['type'] ?? null;

        return is_string($type) ? (self::METHODS[$type] ?? 'other') : null;
    }

    private function euros(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ').' €';
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
