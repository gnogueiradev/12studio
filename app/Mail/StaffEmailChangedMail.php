<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Services\BrandSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Aviso para o email ANTIGO de uma conta da equipa quando o email muda
 * (revisao de seguranca de 2026-12-10). O email e o destino do link de
 * reposicao de password: quem o muda fica com a conta, e o novo endereco
 * nunca avisaria o dono verdadeiro.
 *
 * So texto, sem o modelo: a fila serializava o User e, quando o envio
 * corresse, o email ja seria o novo.
 */
class StaffEmailChangedMail extends Mailable implements ShouldQueue
{
    use DeclaresEmailFamily, Queueable, SerializesModels;

    public function __construct(
        public string $staffName,
        public string $previousEmail,
        public string $newEmail,
        public string $by,
        public bool $isOwner,
    ) {
        $this->afterCommit();
    }

    protected function emailFamily(): string
    {
        return EmailFamily::INTERNAL;
    }

    protected function emailKind(): string
    {
        return 'staff_email_changed';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: app(BrandSettings::class)->name().': o email da tua conta foi mudado',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.staff.email-changed',
            with: [
                'staffName' => $this->staffName,
                'previousEmail' => $this->previousEmail,
                'newEmail' => $this->newEmail,
                'by' => $this->by,
                'isOwner' => $this->isOwner,
                'brand' => app(BrandSettings::class)->name(),
            ],
        );
    }
}
