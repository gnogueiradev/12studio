<?php

namespace App\Stats;

use App\Services\SettingService;
use LogicException;

/**
 * Os dois interruptores das metricas de visitas. Nascem desligados (so o dono
 * os liga, no backoffice; o MCP nao mexe nisto):
 * - `counting` ("Contar visitas"): contadores diarios agregados, sem
 *   identificadores;
 * - `journeys` ("Percurso das visitas"): so se liga com `counting` ligado, e
 *   desligar `counting` desliga os dois.
 */
final class VisitStats
{
    public const COUNTING_KEY = 'stats.counting';

    public const JOURNEYS_KEY = 'stats.journeys';

    public function __construct(private SettingService $settings) {}

    public function countingEnabled(): bool
    {
        return (bool) $this->settings->get(self::COUNTING_KEY, false);
    }

    public function journeysEnabled(): bool
    {
        return $this->countingEnabled()
            && (bool) $this->settings->get(self::JOURNEYS_KEY, false);
    }

    public function enableCounting(): void
    {
        $this->settings->set(self::COUNTING_KEY, true);
    }

    public function disableCounting(): void
    {
        $this->settings->set(self::COUNTING_KEY, false);
        $this->settings->set(self::JOURNEYS_KEY, false);
    }

    public function enableJourneys(): void
    {
        if (! $this->countingEnabled()) {
            throw new LogicException('O percurso das visitas so se liga com a contagem ligada.');
        }

        $this->settings->set(self::JOURNEYS_KEY, true);
    }

    public function disableJourneys(): void
    {
        $this->settings->set(self::JOURNEYS_KEY, false);
    }
}
