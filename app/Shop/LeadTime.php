<?php

namespace App\Shop;

use App\Models\Variant;
use App\Services\PricingSettings;

/**
 * O prazo de quem compra por encomenda, a crescer com a quantidade.
 *
 * Cada linha ocupa pratos: ⌈qtd ÷ pecas por prato⌉, cada um com o tempo das
 * pecas que leva (o ultimo so com as que sobram). Os pratos arrumam-se, pela
 * ordem das linhas, em dias de `print_hours_per_day` horas; um prato nunca se
 * parte a meio — se nao cabe no que sobra do dia vai para o seguinte, e um
 * prato maior do que um dia ocupa os dias que precisar sozinho. Com `d` os
 * dias ocupados (pelo menos 1) e `base` os dias de producao declarados no
 * produto (o maior entre as linhas), o prazo e `[base + d - 1, base + d + 1]`.
 *
 * Sem dados nao se inventa: uma linha sem pecas por prato, sem minutos por
 * peca, ou de um produto sem dias de producao nao acrescenta dias, e sem
 * nenhum prato o prazo e o de sempre, `[base, base + 2]`. Sem dias de
 * producao em nenhuma linha nao ha prazo (null), como antes.
 *
 * Todas as linhas sao tratadas como por encomenda: quem chama ja separou as
 * que estao prontas a enviar. A conta e so esta — a montra recebe as tabelas
 * feitas, o TypeScript nao a repete.
 */
final class LeadTime
{
    public function __construct(
        private PricingSettings $pricing,
    ) {}

    /**
     * @param  iterable<array{variant: Variant, qty: int}>  $lines  com o `product` de cada variante carregado
     * @return array{int, int}|null
     */
    public function forLines(iterable $lines): ?array
    {
        $base = null;
        $plates = [];

        foreach ($lines as $line) {
            $variant = $line['variant'];
            $days = $variant->product->production_time_days;

            if ($days === null || $days <= 0) {
                continue;
            }

            $base = max($base ?? 0, $days);
            array_push($plates, ...self::plates($variant, $line['qty']));
        }

        if ($base === null) {
            return null;
        }

        $occupied = $this->daysFor($plates);

        return [$base + $occupied - 1, $base + $occupied + 1];
    }

    /**
     * @return array{int, int}|null
     */
    public function forVariant(Variant $variant, int $qty): ?array
    {
        return $this->forLines([['variant' => $variant, 'qty' => $qty]]);
    }

    /**
     * O prazo de cada quantidade de 1 a `$max`, no indice `qtd - 1`: a tabela
     * de que o seletor da pagina do produto escolhe.
     *
     * @return list<array{int, int}|null>
     */
    public function byQuantity(Variant $variant, int $max): array
    {
        $table = [];

        for ($qty = 1; $qty <= $max; $qty++) {
            $table[] = $this->forVariant($variant, $qty);
        }

        return $table;
    }

    /**
     * Os minutos de cada prato de uma linha: os cheios primeiro, o parcial
     * no fim. Sem pecas por prato ou sem minutos por peca, nenhum.
     *
     * @return list<int>
     */
    private static function plates(Variant $variant, int $qty): array
    {
        $perPlate = $variant->pieces_per_plate;
        $minutes = $variant->printing_time_minutes;

        if ($perPlate === null || $perPlate <= 0 || $minutes === null || $minutes <= 0 || $qty <= 0) {
            return [];
        }

        $plates = array_fill(0, intdiv($qty, $perPlate), $perPlate * $minutes);

        if ($qty % $perPlate > 0) {
            $plates[] = ($qty % $perPlate) * $minutes;
        }

        return $plates;
    }

    /**
     * Arruma os pratos em dias de capacidade fixa e devolve quantos dias
     * ocupam (pelo menos 1). Em minutos inteiros, nunca em horas com virgula.
     *
     * @param  list<int>  $plates
     */
    private function daysFor(array $plates): int
    {
        $cap = $this->pricing->printHoursPerDay() * 60;
        $days = 1;
        $used = 0;

        foreach ($plates as $m) {
            // Maior do que um dia: comeca num dia novo (se o de hoje ja tem
            // alguma coisa), ocupa os que precisar, e o seguinte vai para outro.
            if ($m > $cap) {
                $days += ($used > 0 ? 1 : 0) + intdiv($m - 1, $cap);
                $used = $cap;

                continue;
            }

            if ($used + $m > $cap) {
                $days++;
                $used = 0;
            }

            $used += $m;
        }

        return $days;
    }
}
