<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\HasMailLocale;
use App\Models\Order;
use App\Models\ShippingSwitchOffer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A proposta de receber a encomenda pelos CTT, que o dono manda quando nao
 * consegue combinar a entrega em mao. Transacional: leva o link para pagar os
 * portes e nada de promocao.
 */
class ShippingSwitchOfferMail extends Mailable implements ShouldQueue
{
    use DeclaresEmailFamily, HasMailLocale, Queueable, SerializesModels;

    public function __construct(
        public Order $order,
        public ShippingSwitchOffer $offer,
        public string $url,
    ) {
        $this->afterCommit();
    }

    protected function emailFamily(): string
    {
        return EmailFamily::TRANSACTIONAL;
    }

    protected function emailKind(): string
    {
        return 'shipping_switch_offer';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('emails.orders.shipping_switch.subject', ['number' => $this->order->order_number], $this->mailLocale()),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.orders.shipping-switch-offer',
            with: [
                'order' => $this->order,
                'url' => $this->url,
                'amount' => MailFormat::money($this->offer->amount_cents, $this->mailLocale()),
            ],
        );
    }
}
