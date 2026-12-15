<?php

namespace App\Email\Locale;

use Carbon\CarbonInterface;

/**
 * O dinheiro e as datas dos emails, na lingua do email. Em portugues (e em
 * espanhol e frances, que escrevem o euro da mesma maneira) e exatamente o
 * de sempre: `1 234,56 €`. Em ingles, `€1,234.56`. A data curta e `d/m/Y` em
 * todas as linguas.
 */
final class MailFormat
{
    public static function money(int $cents, string $locale): string
    {
        if ($locale === 'en') {
            return '€'.number_format($cents / 100, 2, '.', ',');
        }

        return number_format($cents / 100, 2, ',', ' ').' €';
    }

    /**
     * Texto que um cliente escreveu, para dentro de uma celula de tabela
     * markdown de um email: sem HTML (`e()`), sem markdown (negrito, links,
     * etc. ficam como texto), numa so linha e sem `|`. O `#` fica de fora de
     * proposito: estragaria as entidades do `e()` (`&#039;`) e so conta ao
     * comeco de uma linha, que nunca e aqui.
     */
    public static function inlineText(string $text): string
    {
        $text = e((string) preg_replace('/\s+/u', ' ', $text));
        $text = (string) preg_replace('/([\\\\`*_~\[\]()!])/', '\\\\$1', $text);

        return str_replace('|', '&#124;', $text);
    }

    /** Uma percentagem de desconto: `10 %`, ou `10%` em ingles. */
    public static function percent(int|float $value, string $locale): string
    {
        return $locale === 'en' ? "{$value}%" : "{$value} %";
    }

    public static function date(CarbonInterface $date, string $locale): string
    {
        return $date->format('d/m/Y');
    }

    /**
     * O prazo por extenso, como no painel Multibanco: "2 de dezembro de 2026,
     * 10:49" (o de sempre, em portugues), "2 de diciembre de 2026, 10:49",
     * "2 December 2026, 10:49" e "2 décembre 2026, 10:49". Na hora de `$date`
     * (quem chama poe o fuso), sem mexer no objeto que recebe.
     */
    public static function deadline(CarbonInterface $date, string $locale): string
    {
        [$carbonLocale, $format] = match ($locale) {
            'pt' => ['pt_PT', 'j \d\e F \d\e Y, H:i'],
            'es' => ['es', 'j \d\e F \d\e Y, H:i'],
            default => [$locale, 'j F Y, H:i'],
        };

        return $date->copy()->locale($carbonLocale)->translatedFormat($format);
    }
}
