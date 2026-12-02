<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\Order;
use App\Services\BrandSettings;
use App\Stripe\MultibancoReference;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * O aviso de que a referencia Multibanco de uma encomenda da loja ainda por
 * pagar expira em breve (App\Automations\MultibancoExpiringAutomation). E
 * transacional: sem promocao e sem saida de marketing.
 *
 * O painel e o da confirmacao, com a referencia guardada lida na hora de
 * sair (nunca o Stripe). Sem ela (ja paga ou expirada), sai sem painel: a
 * automacao nunca o manda assim.
 */
class MultibancoExpiringMail extends Mailable
{
    use DeclaresEmailFamily, UsesEmailTemplate;

    /** @var array{entity: string, reference: string, amount: string, until: string, url: string|null}|null */
    private ?array $multibanco = null;

    private bool $resolved = false;

    public function __construct(
        public Order $order,
    ) {}

    protected function emailFamily(): string
    {
        return EmailFamily::TRANSACTIONAL;
    }

    protected function emailKind(): string
    {
        return 'multibanco_expiring';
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
        $multibanco = $this->multibanco();

        if ($multibanco !== null && $multibanco['url'] !== null) {
            $multibanco['url'] = $this->link($multibanco['url']);
        }

        return new Content(
            markdown: 'mail.orders.multibanco-expiring',
            with: [
                'order' => $this->order,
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
        return 'multibanco_expiring';
    }

    /**
     * Sem o nome, como a confirmacao: numa compra sem conta e o que quem
     * comprou escreveu.
     *
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'encomenda' => $this->order->order_number,
            'total' => MailFormat::money($this->order->total_cents, $this->mailLocale()),
            'validade' => $this->multibanco()['until'] ?? '',
            'marca' => app(BrandSettings::class)->name(),
        ];
    }

    /** @return array{entity: string, reference: string, amount: string, until: string, url: string|null}|null */
    private function multibanco(): ?array
    {
        if (! $this->resolved) {
            $this->resolved = true;
            $reference = MultibancoReference::current($this->order);
            $this->multibanco = $reference === null ? null : MultibancoReference::display($this->order, $reference, $this->mailLocale());
        }

        return $this->multibanco;
    }
}
