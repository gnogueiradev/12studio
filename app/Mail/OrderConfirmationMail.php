<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\Order;
use App\Services\BrandSettings;
use App\Stripe\MultibancoReference;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * O email da encomenda registada. Numa compra por Multibanco ainda por pagar
 * leva a referencia: a pagina do Stripe onde o cliente a viu nao tem caminho
 * de volta para a loja, e este email e o sitio onde a reencontra.
 */
class OrderConfirmationMail extends Mailable implements ShouldQueue
{
    use DeclaresEmailFamily, Queueable, SerializesModels, UsesEmailTemplate;

    /** @var array{entity: string, reference: string, amount: string, until: string, url: string|null}|null */
    private ?array $multibanco = null;

    private bool $resolved = false;

    public function __construct(
        public Order $order,
    ) {
        // O worker so pode ler a encomenda depois do commit da transacao
        // que a criou (config/queue.php ja usa after_commit).
        $this->afterCommit();
    }

    protected function emailFamily(): string
    {
        return EmailFamily::TRANSACTIONAL;
    }

    protected function emailKind(): string
    {
        return 'order_confirmation';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->templateSubject($this->multibanco() === null ? 'subject' : 'subject_multibanco'),
        );
    }

    public function content(): Content
    {
        $prose = $this->templateProse('intro', 'outro');
        $multibanco = $this->multibanco();

        if ($multibanco !== null && $multibanco['url'] !== null) {
            $multibanco['url'] = $this->link($multibanco['url']);
        }

        return new Content(
            markdown: 'mail.orders.confirmation',
            with: [
                // O dinheiro e os nomes dos produtos (ProductNames) na lingua do email.
                'mailLocale' => $this->mailLocale(),
                'order' => $this->order->loadMissing('items.variant.product'),
                'intro' => $prose['intro'],
                'outro' => $prose['outro'],
                // Uma introducao sem o numero (ou apagada) nao o tira do email.
                'showOrderNumber' => ! str_contains($prose['intro']->plain, $this->order->order_number),
                'multibanco' => $multibanco,
            ],
        );
    }

    protected function templateKey(): string
    {
        return 'order_confirmation';
    }

    /**
     * Sem o nome (ver o TemplateCatalog).
     *
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'encomenda' => $this->order->order_number,
            'total' => MailFormat::money($this->order->total_cents, $this->mailLocale()),
            'marca' => app(BrandSettings::class)->name(),
        ];
    }

    /**
     * Pedida ao Stripe no worker, uma vez por envio, se o aviso do Stripe
     * ainda nao a tiver guardado. So numa encomenda por pagar.
     *
     * @return array{entity: string, reference: string, amount: string, until: string, url: string|null}|null
     */
    private function multibanco(): ?array
    {
        if (! $this->resolved) {
            $this->resolved = true;
            $reference = $this->order->payment_status === 'pending'
                ? app(MultibancoReference::class)->fetch($this->order)
                : null;

            if ($reference !== null) {
                $this->multibanco = MultibancoReference::display($this->order, $reference, $this->mailLocale());
            }
        }

        return $this->multibanco;
    }
}
