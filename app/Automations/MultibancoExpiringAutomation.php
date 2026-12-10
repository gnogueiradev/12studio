<?php

namespace App\Automations;

use App\Email\EmailFamily;
use App\Mail\MultibancoExpiringMail;
use App\Models\AutomationRun;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PromoCode;
use App\Stripe\MultibancoReference;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use RuntimeException;

/**
 * O aviso de que a referencia Multibanco expira em breve: uma encomenda da
 * loja (nasceu de um checkout) ainda por pagar, cuja referencia guardada
 * expira entre 6 e 48 horas depois. Menos de 6 horas ja nao da tempo; a
 * janela tambem impede que ligar a automacao avise encomendas antigas.
 *
 * Transacional (so passa pela supressao), sem promocao. Um aviso por
 * encomenda (o sujeito), passo 1.
 */
class MultibancoExpiringAutomation extends Automation
{
    public const KEY = 'multibanco_expiring';

    public const STEP = 1;

    /** A janela, em horas antes de a referencia expirar. */
    private const FROM_HOURS = 6;

    private const UNTIL_HOURS = 48;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Referência Multibanco a expirar';
    }

    public function description(): string
    {
        return 'Um aviso, entre 48 e 6 horas antes de a referência expirar, a quem comprou na loja por Multibanco e ainda não pagou.';
    }

    public function templateKeys(): array
    {
        return ['multibanco_expiring'];
    }

    /**
     * Uma lista (e nao um cursor): o varrimento escreve enquanto a percorre.
     * O prazo vive no JSON da referencia: filtra-se aqui, entre as poucas
     * encomendas da loja ainda por pagar.
     *
     * @return list<AutomationCandidate>
     */
    public function due(CarbonImmutable $now): array
    {
        $from = $now->addHours(self::FROM_HOURS)->getTimestamp();
        $until = $now->addHours(self::UNTIL_HOURS)->getTimestamp();
        $candidates = [];

        $orders = Order::query()
            ->where('status', 'pending_payment')
            ->where('payment_status', 'pending')
            ->whereIn('sales_channel', ['website', 'manual'])
            ->whereNotNull('multibanco_reference')
            // Calada: demasiadas por pagar na mesma caixa de correio
            // (CheckoutCompletion; revisao de seguranca de 2026-12-10).
            ->where('mail_muted', false)
            ->whereIn('id', Checkout::query()->whereNotNull('order_id')->select('order_id'))
            ->orderBy('id')
            ->get();

        foreach ($orders as $order) {
            $reference = $order->multibanco_reference;
            $email = PromoCode::normalizeEmail($order->email);

            if (! is_array($reference) || $email === null) {
                continue;
            }

            $expiresAt = $reference['expires_at'];

            if ($expiresAt < $from || $expiresAt > $until) {
                continue;
            }

            $candidates[] = new AutomationCandidate('order', $order->id, self::STEP, $email, EmailFamily::TRANSACTIONAL, $now);
        }

        return $candidates;
    }

    /** Ainda por pagar e com a referencia por expirar. */
    public function stillApplies(AutomationRun $run): bool
    {
        $order = Order::query()->find($run->subject_id);

        return $order !== null
            && $order->status === 'pending_payment'
            && $order->payment_status === 'pending'
            && ! $order->mail_muted
            && MultibancoReference::current($order) !== null;
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        $order = Order::query()->findOrFail($run->subject_id);

        // O `stillApplies` acabou de o confirmar; sem a referencia, o email
        // nao tem o que dizer.
        if (MultibancoReference::current($order) === null) {
            throw new RuntimeException("A encomenda #{$order->id} ja nao tem a referencia Multibanco por pagar.");
        }

        return $this->inLocale(new MultibancoExpiringMail($order), $locale);
    }
}
