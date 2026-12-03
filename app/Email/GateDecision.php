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

    /**
     * `marketing` de uma inscricao confirmada que nao aceita o tema da linha
     * (sem tema, o resumo mensal): a pessoa nao o escolheu.
     */
    public const REASON_NO_TOPIC = 'no_topic';

    /** `customer` de quem nao esta na base (`CustomerBase`). */
    public const REASON_NO_CUSTOMER_BASE = 'no_customer_base';

    /** Fora das horas de envio (SendingRules, por omissao 09:00-20:00 de Lisboa): espera. */
    public const REASON_QUIET_HOURS = 'quiet_hours';

    /** Ja saiu o do dia (de Lisboa) para este endereco: espera. */
    public const REASON_DAILY_CAP = 'daily_cap';

    /**
     * Uma linha da newsletter cujo endereco tem hoje um email de automacao
     * (`marketing` ou `customer`) por sair: espera pelo dia seguinte, para o
     * limite diario nao o empurrar.
     */
    public const REASON_AUTOMATION_FIRST = 'automation_first';

    /** A automacao foi desligada depois de a linha entrar na fila. */
    public const REASON_AUTOMATION_OFF = 'automation_off';

    /** Ja nao faz sentido (pagou, o sujeito desapareceu): o `stillApplies` da automacao. */
    public const REASON_NO_LONGER_APPLIES = 'no_longer_applies';

    /** Sem base legal para o mandar (nem cliente, nem inscrito): a corrida fica, sem email. */
    public const REASON_NO_BASE = 'no_base';

    /** O envio do resto de um teste A/B foi parado (`NewsletterSender::cancel`) antes de a linha sair. */
    public const REASON_CAMPAIGN_STOPPED = 'campaign_stopped';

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
