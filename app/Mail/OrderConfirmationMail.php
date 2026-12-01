<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Models\Order;
use App\Services\BrandSettings;
use App\Stripe\MultibancoReference;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * O email da encomenda registada. Numa compra por Multibanco ainda por pagar
 * leva a referencia: a pagina do Stripe onde o cliente a viu nao tem caminho
 * de volta para a loja, e este email e o sitio onde a reencontra.
 */
class OrderConfirmationMail extends Mailable implements ShouldQueue
{
    use DeclaresEmailFamily, Queueable, SerializesModels;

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
            subject: $this->multibanco() === null
                ? "Encomenda {$this->order->order_number} confirmada"
                : "Encomenda {$this->order->order_number}: falta o pagamento",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.orders.confirmation',
            with: [
                'order' => $this->order->loadMissing('items'),
                'brand' => app(BrandSettings::class)->name(),
                'multibanco' => $this->multibanco(),
            ],
        );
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
                // O prazo na hora de Lisboa, por extenso: "2 de dezembro de 2026, 10:49".
                $until = Carbon::createFromTimestamp($reference['expires_at'], 'Europe/Lisbon');
                $until->locale('pt_PT');

                $this->multibanco = [
                    'entity' => $reference['entity'],
                    // Como nos multibancos: 123 456 789.
                    'reference' => trim(chunk_split($reference['reference'], 3, ' ')),
                    'amount' => number_format($this->order->total_cents / 100, 2, ',', ' ').' €',
                    'until' => $until->translatedFormat('j \d\e F \d\e Y, H:i'),
                    'url' => $reference['voucher_url'],
                ];
            }
        }

        return $this->multibanco;
    }
}
