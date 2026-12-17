<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\Order;
use App\Services\BrandSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * "A fatura esta pronta": o link para descarregar o PDF carregado no
 * backoffice. O link e assinado (`Order::invoiceDownloadUrl`) e vai direto,
 * nunca pelo seguimento de cliques; na pre-visualizacao e so a loja.
 */
class InvoiceAvailableMail extends Mailable implements ShouldQueue
{
    use DeclaresEmailFamily, Queueable, SerializesModels, UsesEmailTemplate;

    public function __construct(
        public Order $order,
    ) {
        $this->afterCommit();
    }

    protected function emailFamily(): string
    {
        return EmailFamily::TRANSACTIONAL;
    }

    protected function emailKind(): string
    {
        return 'invoice_available';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->templateSubject(),
        );
    }

    public function content(): Content
    {
        $prose = $this->templateProse('intro', 'outro');

        return new Content(
            markdown: 'mail.orders.invoice-available',
            with: [
                'order' => $this->order,
                'intro' => $prose['intro'],
                'outro' => $prose['outro'],
                // Uma introducao sem o numero (ou apagada) nao o tira do email.
                'showOrderNumber' => ! str_contains($prose['intro']->plain, $this->order->order_number),
                // Na pre-visualizacao nem se monta o URL verdadeiro.
                'downloadUrl' => $this->inertLinks ? $this->link('') : (string) $this->order->invoiceDownloadUrl(),
            ],
        );
    }

    /**
     * Na hora de sair (o worker, depois da fila): sem PDF nao ha email, e com
     * um PDF trocado entretanto o link e o de agora. O Laravel nao tem
     * `shouldSend` nos Mailables; a pre-visualizacao e o teste do backoffice
     * (`inertLinks`) saem sempre.
     *
     * @param  MailFactory|Mailer  $mailer
     */
    public function send($mailer): ?SentMessage
    {
        if ($this->inertLinks) {
            return parent::send($mailer);
        }

        $order = $this->order->fresh();

        if ($order?->invoice_path === null) {
            Log::info('Email da fatura largado: a encomenda ja nao tem PDF.', ['order_id' => $this->order->id]);

            return null;
        }

        $this->order = $order;
        $sent = parent::send($mailer);

        // So aqui o email saiu de facto: o backoffice (`invoice_emailed_at`)
        // nao diz "enviada" por um email que ficou na fila ou falhou no worker.
        if ($sent !== null) {
            Order::query()->whereKey($order->id)->update(['invoice_emailed_at' => now()]);
            Log::info('Fatura enviada ao cliente por email.', ['order_id' => $order->id]);
        }

        return $sent;
    }

    protected function templateKey(): string
    {
        return 'invoice_available';
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'nome' => $this->order->customer_name,
            'encomenda' => $this->order->order_number,
            'total' => MailFormat::money($this->order->total_cents, $this->mailLocale()),
            'marca' => app(BrandSettings::class)->name(),
        ];
    }
}
