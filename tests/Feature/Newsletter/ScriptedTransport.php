<?php

namespace Tests\Feature\Newsletter;

use Closure;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Um servidor de email de teste: guarda o que aceita e, quando lhe mandam,
 * recusa como um SMTP a serio (lanca a excecao seguinte do guiao). Entra pelo
 * Mail::extend, por isso o envio passa pelo Mailer verdadeiro.
 */
final class ScriptedTransport extends AbstractTransport
{
    /** @var list<Throwable|null> o que acontece a cada envio, por ordem; null aceita */
    public array $script = [];

    /** @var list<Email> */
    public array $sent = [];

    /**
     * Cada vez que um email chegou ao servidor, aceite ou nao: o destinatario.
     * Uma recusa depois do DATA pode ter entregado na mesma.
     *
     * @var list<string>
     */
    public array $handedOver = [];

    /** Corre antes de cada envio (para simular outra corrida a meio). */
    public ?Closure $beforeSend = null;

    protected function doSend(SentMessage $message): void
    {
        if ($this->beforeSend !== null) {
            $before = $this->beforeSend;
            $this->beforeSend = null;
            $before();
        }

        $original = $message->getOriginalMessage();
        assert($original instanceof Email);
        $this->handedOver[] = $original->getTo()[0]->getAddress();

        $next = array_shift($this->script);

        if ($next instanceof Throwable) {
            throw $next;
        }

        $this->sent[] = $original;
    }

    /** @return list<string> */
    public function recipients(): array
    {
        return array_map(
            fn (Email $email): string => $email->getTo()[0]->getAddress(),
            $this->sent,
        );
    }

    public function __toString(): string
    {
        return 'scripted://';
    }
}
