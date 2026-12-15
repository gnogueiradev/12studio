<?php

namespace App\Stats;

/**
 * A soma da amostra do percurso enquanto o relatorio le as visitas, uma a
 * uma: quantas, onde sairam, os percursos (as primeiras paginas) e os
 * segundos totais. So existe dentro de `VisitReport`.
 */
final class VisitTally
{
    /** Passos de cada percurso comum. */
    public const JOURNEY_STEPS = 3;

    public int $visits = 0;

    public int $seconds = 0;

    /** @var array<string, int> */
    public array $exits = [];

    /** @var array<string, int> */
    public array $journeys = [];

    /**
     * @param  list<string>  $steps  as paginas da visita, por ordem de `seen_at`
     */
    public function add(array $steps, int $started, int $ended): void
    {
        if ($steps === []) {
            return;
        }

        $this->visits++;
        $this->seconds += max(0, $ended - $started);

        $exit = $steps[array_key_last($steps)];
        $this->exits[$exit] = ($this->exits[$exit] ?? 0) + 1;

        $key = (string) json_encode(array_slice($steps, 0, self::JOURNEY_STEPS));
        $this->journeys[$key] = ($this->journeys[$key] ?? 0) + 1;
    }
}
