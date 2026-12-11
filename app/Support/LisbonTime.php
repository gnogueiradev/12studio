<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * "2026-12-12 10:00" — uma data guardada (no fuso da aplicacao) em hora de
 * Lisboa (`email.timezone`), como o backoffice e o MCP das campanhas a
 * mostram. Um so sitio para os dois.
 */
class LisbonTime
{
    public static function format(?CarbonInterface $at): ?string
    {
        return $at?->toImmutable()->setTimezone((string) config('email.timezone'))->format('Y-m-d H:i');
    }

    /** O contrario: "2026-12-12 10:00" lido em hora de Lisboa, no fuso da aplicacao. */
    public static function parse(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i', $value, (string) config('email.timezone'))
            ->setTimezone((string) config('app.timezone'));
    }
}
