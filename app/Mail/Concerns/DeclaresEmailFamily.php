<?php

namespace App\Mail\Concerns;

use App\Email\EmailFamily;
use Illuminate\Mail\Mailables\Headers;

/**
 * Cada Mailable diz a que familia pertence (`App\Email\EmailFamily`) e que
 * email e. Vai nos cabecalhos `X-Email-Family` e `X-Email-Kind`: e por eles
 * que o `GuardDirectMail` decide a supressao e o `RecordDirectMail` regista o
 * envio.
 *
 * Os Mailables que ja tem o seu `headers()` juntam-lhe `...$this->familyHeaders()`.
 */
trait DeclaresEmailFamily
{
    /** Uma das `App\Email\EmailFamily`. */
    abstract protected function emailFamily(): string;

    /** O nome da classe em snake_case, sem `_mail`. */
    abstract protected function emailKind(): string;

    /**
     * @return array<string, string>
     */
    public function familyHeaders(): array
    {
        return [
            EmailFamily::HEADER => $this->emailFamily(),
            EmailFamily::KIND_HEADER => $this->emailKind(),
        ];
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->familyHeaders());
    }
}
