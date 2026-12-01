<?php

namespace App\Automations;

use App\Models\PromoCode;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Um sujeito que uma automacao quer tratar: o que o `due()` devolve e o que o
 * `Automations::schedule` agenda.
 *
 * - `email`: para onde vai, normalizado aqui;
 * - `family`: a familia do email (`App\Email\EmailFamily`); `null` e "sem
 *   base legal" (a corrida fica, com `no_base`, e sem email);
 * - `runAt`: a partir de quando pode sair (`next_attempt_at`);
 * - `skipReason`: para registar a corrida sem email com outro motivo que
 *   nao o `no_base`.
 */
final readonly class AutomationCandidate
{
    public string $email;

    public function __construct(
        public string $subjectType,
        public int $subjectId,
        public int $step,
        string $email,
        public ?string $family,
        public CarbonImmutable $runAt,
        public ?string $skipReason = null,
    ) {
        $this->email = PromoCode::normalizeEmail($email)
            ?? throw new InvalidArgumentException('Um candidato de uma automacao precisa de um email.');
    }

    /** Da um email (tem familia e nada o faz saltar ja). */
    public function sends(): bool
    {
        return $this->family !== null && $this->skipReason === null;
    }
}
