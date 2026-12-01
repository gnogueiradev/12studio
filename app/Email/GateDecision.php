<?php

namespace App\Email;

use Carbon\CarbonImmutable;

/**
 * O que o OutboxGate decide sobre um email: sai, salta de vez (com o motivo
 * em `skip_reason`) ou espera ate `until`.
 */
final readonly class GateDecision
{
    public const SEND = 'send';

    public const SKIP = 'skip';

    public const DEFER = 'defer';

    /** Esta na lista de supressao para esta familia. */
    public const REASON_SUPPRESSED = 'suppressed';

    /** `marketing` sem uma inscricao confirmada na newsletter, agora. */
    public const REASON_NO_CONSENT = 'no_consent';

    /** `customer` de quem nao esta na base (`CustomerBase`). */
    public const REASON_NO_CUSTOMER_BASE = 'no_customer_base';

    /** Fora das 09:00-20:00 de Lisboa: espera. */
    public const REASON_QUIET_HOURS = 'quiet_hours';

    /** Ja saiu o do dia (de Lisboa) para este endereco: espera. */
    public const REASON_DAILY_CAP = 'daily_cap';

    private function __construct(
        public string $action,
        public ?string $reason = null,
        public ?CarbonImmutable $until = null,
    ) {}

    public static function send(): self
    {
        return new self(self::SEND);
    }

    public static function skip(string $reason): self
    {
        return new self(self::SKIP, $reason);
    }

    public static function defer(CarbonImmutable $until, string $reason): self
    {
        return new self(self::DEFER, $reason, $until);
    }
}
