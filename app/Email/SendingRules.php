<?php

namespace App\Email;

use App\Services\SettingService;

/**
 * As regras de hora de envio e limite diário de `marketing` e `customer`.
 *
 * O portão de saída (`OutboxGate`) pergunta-as a cada email na hora de sair,
 * mas só contam as famílias `marketing` e `customer`: os `request` e os
 * `transactional` nem esperam nem contam. São regras da casa, não afinações.
 *
 * O dono pode alterá-las no painel de marketing. Sem valor guardado, ou com um
 * valor fora do intervalo permitido, vale o que está em `config/email.php`.
 *
 * Guarda o `SettingService` com que foi construída: um processo de longa
 * duração tem de a resolver outra vez para ver as mudanças (o `emails:send`
 * corre como processo novo todos os minutos).
 */
final class SendingRules
{
    public const KEY_OPENS = 'email.sending.opens';

    public const KEY_CLOSES = 'email.sending.closes';

    public const KEY_DAILY_CAP = 'email.sending.daily_cap';

    public const OPENS_MIN = 7;

    public const OPENS_MAX = 12;

    public const CLOSES_MIN = 17;

    public const CLOSES_MAX = 22;

    public const CAP_MIN = 1;

    public const CAP_MAX = 3;

    public function __construct(private SettingService $settings) {}

    public function opens(): int
    {
        return $this->saved(self::KEY_OPENS, self::OPENS_MIN, self::OPENS_MAX, (int) config('email.quiet_hours')[0]);
    }

    public function closes(): int
    {
        return $this->saved(self::KEY_CLOSES, self::CLOSES_MIN, self::CLOSES_MAX, (int) config('email.quiet_hours')[1]);
    }

    public function dailyCap(): int
    {
        return $this->saved(self::KEY_DAILY_CAP, self::CAP_MIN, self::CAP_MAX, (int) config('email.daily_cap'));
    }

    public function timezone(): string
    {
        return (string) config('email.timezone');
    }

    public function update(int $opens, int $closes, int $dailyCap): void
    {
        $this->settings->setMany([
            self::KEY_OPENS => $opens,
            self::KEY_CLOSES => $closes,
            self::KEY_DAILY_CAP => $dailyCap,
        ]);
    }

    /** @return array{opens: int, closes: int, daily_cap: int} */
    public function toArray(): array
    {
        return [
            'opens' => $this->opens(),
            'closes' => $this->closes(),
            'daily_cap' => $this->dailyCap(),
        ];
    }

    private function saved(string $key, int $min, int $max, int $default): int
    {
        $value = $this->settings->get($key);
        if ($value === null) {
            return $default;
        }

        $value = is_string($value) && preg_match('/^\d+$/', $value) ? (int) $value : $value;

        if (is_int($value) && $value >= $min && $value <= $max) {
            return $value;
        }

        return $default;
    }
}
