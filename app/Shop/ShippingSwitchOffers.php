<?php

namespace App\Shop;

use App\Email\Locale\MailFormat;
use App\Email\Locale\MailLocale;
use App\Mail\ShippingSwitchOfferMail;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\ShippingSwitchOffer;
use App\Models\User;
use App\Stripe\StripeHooks;
use App\Support\LocalizedUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A proposta de envio por CTT: o dono nao consegue combinar a entrega em mao
 * e propoe ao cliente receber a encomenda pelos CTT, pagando os portes. Ate
 * ele pagar a encomenda fica parada a espera (nada muda no estado dela).
 */
class ShippingSwitchOffers
{
    /**
     * Estados em que ja nao ha nada a propor nem a pagar. A enviada tambem: ja
     * saiu das maos do dono, e passar a CTT nao serve de nada.
     */
    public const CLOSED = ['shipped', 'delivered', 'cancelled', 'refunded'];

    public function __construct(
        private StripeHooks $stripe,
    ) {}

    /**
     * A unica regra de "esta proposta ainda se pode pagar": a pagina, o
     * pedido do Stripe, o aviso do pagamento e o botao da conta usam-na, para
     * nunca haver uma que oferece o que a outra recusa (o cliente pagava e so
     * ficava uma nota de reembolso). Proposta em aberto, encomenda ainda em
     * entrega em mao e por fechar. Recebe a encomenda a parte para o aviso do
     * Stripe a ver nas linhas trancadas.
     */
    public static function payable(ShippingSwitchOffer $offer, Order $order): bool
    {
        return $offer->isOpen()
            && $order->isHandDelivery()
            && ! in_array($order->status, self::CLOSED, true);
    }

    /**
     * So se propoe numa entrega em mao ja paga, ainda em aberto e sem outra
     * proposta a andar. E a regra do `offer()` e do botao da ficha.
     */
    public function canOffer(Order $order): bool
    {
        return $order->isHandDelivery()
            && $order->hasPayment()
            && ! in_array($order->status, self::CLOSED, true)
            && $order->openShippingSwitchOffer() === null;
    }

    public function offer(Order $order, User $by): ShippingSwitchOffer
    {
        $offer = DB::transaction(function () use ($order, $by): ShippingSwitchOffer {
            // A regra volta a ver-se dentro da transacao, com a linha da
            // encomenda trancada: dois pedidos ao mesmo tempo nao criam duas
            // propostas abertas nem mandam dois emails.
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->canOffer($locked)) {
                throw new RuntimeException('Só se propõe o envio por CTT numa entrega em mão paga, ainda em aberto e sem outra proposta.');
            }

            $offer = $locked->shippingSwitchOffers()->create([
                'token' => Str::random(64),
                // Sempre os portes nacionais, mesmo acima do portes gratis da loja.
                'amount_cents' => (int) config('shop.shipping.national_cents'),
                'status' => ShippingSwitchOffer::OFFERED,
                'offered_at' => now(),
            ]);

            $this->note($locked, $by, 'Proposto envio por CTT ('.MailFormat::money($offer->amount_cents, 'pt').')');

            return $offer;
        });

        // Sem email na encomenda (um contacto so por telefone): a proposta
        // existe na mesma, e o dono copia o link e manda-o ele.
        if (filled($order->email)) {
            Mail::to($order->email)
                ->locale(MailLocale::effective(MailLocale::forOrder($order)))
                ->send(new ShippingSwitchOfferMail($order, $offer, $this->url($offer)));
        }

        return $offer;
    }

    /** Retira a proposta (o dono desistiu, ou a encomenda fechou). */
    public function withdraw(ShippingSwitchOffer $offer, ?User $by): void
    {
        if (! $offer->isOpen()) {
            return;
        }

        DB::transaction(function () use ($offer, $by): void {
            $offer->update(['status' => ShippingSwitchOffer::WITHDRAWN, 'withdrawn_at' => now()]);

            $this->note($offer->order, $by, 'Proposta de envio por CTT retirada');
        });

        // A sessao dos portes que o cliente abriu ainda cobrava 24 horas.
        $this->stripe->offerSessionOutdated($offer);
    }

    /** O link da pagina de pagamento dos portes, no idioma da encomenda. */
    public function url(ShippingSwitchOffer $offer): string
    {
        $order = $offer->order;
        $locale = MailLocale::effective(MailLocale::forOrder($order));

        return rtrim((string) config('app.url'), '/')
            .LocalizedUrl::path("/portes/{$offer->token}", $locale);
    }

    /** Nota no historico, sem mudar de estado (de e para o mesmo estado). */
    private function note(Order $order, ?User $by, string $note): void
    {
        OrderStatusHistory::query()->create([
            'order_id' => $order->getKey(),
            'from_status' => $order->status,
            'to_status' => $order->status,
            'changed_by_user_id' => $by?->getKey(),
            'note' => $note,
        ]);
    }
}
