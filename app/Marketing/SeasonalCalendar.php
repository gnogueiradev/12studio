<?php

namespace App\Marketing;

use App\Models\MarketingDate;
use App\Services\SettingService;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * @phpstan-type Row array{key: string, source: string, id: int|null, name: string, date: string, days_until: int, lead_days: int, prepare_by: string, prepare_expired: bool, subject: string}
 *
 * O calendario de datas sazonais: o catalogo fixo (datas de Portugal), as
 * datas do dono (`MarketingDate`, que se repetem todos os anos) e as do
 * catalogo que ele escondeu.
 *
 * Todas as datas sao dias de calendario, em UTC a meia-noite, sem hora: o
 * "hoje" conta-se em Lisboa (`today()`). Cada linha diz ate quando convem
 * preparar a campanha (a data menos a antecedencia) e se esse prazo ja passou.
 * Os dias que faltam e o prazo contam-se sempre a partir de hoje, nunca do
 * `from` da janela.
 */
final class SeasonalCalendar
{
    /** As chaves (`key`) do catalogo que o dono escondeu. */
    public const KEY_HIDDEN = 'marketing.calendar.hidden';

    public const DEFAULT_DAYS = 90;

    public const MAX_DAYS = 365;

    /**
     * O catalogo, pela ordem do ano. `lead` sao os dias de antecedencia
     * sugeridos; a data de cada um calcula-se em `date()`.
     *
     * @var array<string, array{name: string, lead: int, subject: string}>
     */
    private const CATALOGUE = [
        'new_year' => ['name' => 'Ano Novo', 'lead' => 14, 'subject' => 'Um ano novo cheio de ideias'],
        'valentines' => ['name' => 'Dia dos Namorados', 'lead' => 14, 'subject' => 'Prendas para o Dia dos Namorados'],
        'fathers_day' => ['name' => 'Dia do Pai', 'lead' => 14, 'subject' => 'Prendas para o Dia do Pai'],
        'easter' => ['name' => 'Páscoa', 'lead' => 14, 'subject' => 'Prendas para a Páscoa'],
        'mothers_day' => ['name' => 'Dia da Mãe', 'lead' => 14, 'subject' => 'Prendas para o Dia da Mãe'],
        'childrens_day' => ['name' => 'Dia da Criança', 'lead' => 14, 'subject' => 'Prendas para o Dia da Criança'],
        'back_to_school' => ['name' => 'Regresso às aulas', 'lead' => 21, 'subject' => 'Tudo pronto para o regresso às aulas'],
        'halloween' => ['name' => 'Halloween', 'lead' => 14, 'subject' => 'Ideias para o Halloween'],
        'black_friday' => ['name' => 'Black Friday', 'lead' => 14, 'subject' => 'Black Friday: ideias para oferecer'],
        'cyber_monday' => ['name' => 'Cyber Monday', 'lead' => 14, 'subject' => 'Cyber Monday: as últimas ideias de prendas'],
        'christmas' => ['name' => 'Natal', 'lead' => 30, 'subject' => 'Prendas para o Natal'],
    ];

    public function __construct(private SettingService $settings) {}

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::CATALOGUE);
    }

    /** A Pascoa (domingo) pelo algoritmo de Meeus/Butcher: nao depende da extensao calendar. */
    public static function easter(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return self::day($year, $month, $day);
    }

    /** O dia de uma data do catalogo num ano. */
    public static function date(string $key, int $year): CarbonImmutable
    {
        return match ($key) {
            'new_year' => self::day($year, 1, 1),
            'valentines' => self::day($year, 2, 14),
            'fathers_day' => self::day($year, 3, 19),
            'easter' => self::easter($year),
            // O primeiro domingo de maio.
            'mothers_day' => self::day($year, 5, 1)->firstOfMonth(CarbonImmutable::SUNDAY),
            'childrens_day' => self::day($year, 6, 1),
            'back_to_school' => self::day($year, 9, 1),
            'halloween' => self::day($year, 10, 31),
            'black_friday' => self::blackFriday($year),
            'cyber_monday' => self::blackFriday($year)->addDays(3),
            'christmas' => self::day($year, 12, 25),
            default => throw new InvalidArgumentException("Data sazonal desconhecida: {$key}."),
        };
    }

    /** O "hoje" de Lisboa, como dia de calendario. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', CarbonImmutable::now((string) config('email.timezone'))->toDateString(), 'UTC');
    }

    /**
     * As datas de `from` ate `from + days` (inclusive nos dois lados), por
     * ordem: as do catalogo que nao estao escondidas e as do dono.
     *
     * @return list<Row>
     */
    public function upcoming(CarbonImmutable $from, int $days = self::DEFAULT_DAYS): array
    {
        $from = $from->startOfDay();
        $until = $from->addDays($days);
        $today = $this->today();
        $hidden = $this->hidden();
        $own = MarketingDate::query()->orderBy('id')->get();
        $rows = [];

        for ($year = $from->year; $year <= $until->year; $year++) {
            foreach (self::CATALOGUE as $key => $definition) {
                if (in_array($key, $hidden, true)) {
                    continue;
                }

                $rows[] = $this->row($from, $until, $today, $key, 'catalogue', null, $definition['name'], self::date($key, $year), $definition['lead'], $definition['subject']);
            }

            foreach ($own as $date) {
                $rows[] = $this->row($from, $until, $today, 'own:'.$date->id, 'own', $date->id, $date->name, self::ownDate($date, $year), $date->lead_days, $date->subject ?? $date->name);
            }
        }

        $rows = array_values(array_filter($rows));
        usort($rows, fn (array $a, array $b): int => [$a['date'], $a['key']] <=> [$b['date'], $b['key']]);

        return $rows;
    }

    /**
     * O catalogo inteiro, para o dono mostrar ou esconder cada data.
     *
     * @return list<array{key: string, name: string, hidden: bool}>
     */
    public function catalogue(): array
    {
        $hidden = $this->hidden();

        return array_map(
            fn (string $key): array => ['key' => $key, 'name' => self::CATALOGUE[$key]['name'], 'hidden' => in_array($key, $hidden, true)],
            self::keys(),
        );
    }

    /** @return list<string> */
    public function hidden(): array
    {
        $value = $this->settings->get(self::KEY_HIDDEN);

        return is_array($value)
            ? array_values(array_filter($value, fn (mixed $key): bool => is_string($key) && isset(self::CATALOGUE[$key])))
            : [];
    }

    public function hide(string $key): void
    {
        $this->assertKnown($key);

        $this->settings->set(self::KEY_HIDDEN, array_values(array_unique([...$this->hidden(), $key])));
    }

    public function show(string $key): void
    {
        $this->assertKnown($key);

        $this->settings->set(self::KEY_HIDDEN, array_values(array_diff($this->hidden(), [$key])));
    }

    /** Uma data do dono num ano: o 29/2 cai a 28/2 se o ano nao for bissexto. */
    private static function ownDate(MarketingDate $date, int $year): CarbonImmutable
    {
        $day = $date->month === 2 && $date->day === 29 && ! checkdate(2, 29, $year) ? 28 : $date->day;

        return self::day($year, $date->month, $day);
    }

    private static function blackFriday(int $year): CarbonImmutable
    {
        // A quarta quinta-feira de novembro (Thanksgiving) mais um dia.
        return self::day($year, 11, 1)->nthOfMonth(4, CarbonImmutable::THURSDAY)->addDay();
    }

    private static function day(int $year, int $month, int $day): CarbonImmutable
    {
        return CarbonImmutable::create($year, $month, $day, 0, 0, 0, 'UTC');
    }

    /** @return Row|null null se a data cai fora da janela */
    private function row(CarbonImmutable $from, CarbonImmutable $until, CarbonImmutable $today, string $key, string $source, ?int $id, string $name, CarbonImmutable $date, int $lead, string $subject): ?array
    {
        if ($date->lt($from) || $date->gt($until)) {
            return null;
        }

        $prepareBy = $date->subDays($lead);

        return [
            'key' => $key,
            'source' => $source,
            'id' => $id,
            'name' => $name,
            'date' => $date->toDateString(),
            'days_until' => (int) $today->diffInDays($date),
            'lead_days' => $lead,
            'prepare_by' => $prepareBy->toDateString(),
            // O prazo conta-se a partir de hoje, nao da data de `from`.
            'prepare_expired' => $prepareBy->lt($today),
            'subject' => $subject,
        ];
    }

    private function assertKnown(string $key): void
    {
        if (! isset(self::CATALOGUE[$key])) {
            throw new InvalidArgumentException("Data sazonal desconhecida: {$key}.");
        }
    }
}
