<?php

namespace App\Shop;

use Collator;
use Locale;

/**
 * Os paises para onde se pode pedir um envio fora de Portugal: os codigos
 * ISO 3166-1 de duas letras, sem Portugal (esse e o /finalizar normal), sem
 * as zonas que nao sao paises (UE, ONU, codigos de teste) e sem territorios
 * desabitados. Kosovo (XK) fica: nao tem codigo oficial, mas recebe correio.
 *
 * Os nomes vem do ICU (ext-intl), na lingua da pagina. Para o ICU, "pt" e
 * o portugues do Brasil ("Irã", "Polônia"): a loja escreve em pt_PT.
 */
final class Countries
{
    /** @var list<string> */
    public const CODES = [
        'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AR', 'AS', 'AT', 'AU', 'AW', 'AX', 'AZ', 'BA', 'BB', 'BD', 'BE', 'BF',
        'BG', 'BH', 'BI', 'BJ', 'BL', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS', 'BT', 'BW', 'BY', 'BZ', 'CA', 'CC', 'CD', 'CF', 'CG',
        'CH', 'CI', 'CK', 'CL', 'CM', 'CN', 'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'CY', 'CZ', 'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ',
        'EC', 'EE', 'EG', 'EH', 'ER', 'ES', 'ET', 'FI', 'FJ', 'FK', 'FM', 'FO', 'FR', 'GA', 'GB', 'GD', 'GE', 'GF', 'GG', 'GH',
        'GI', 'GL', 'GM', 'GN', 'GP', 'GQ', 'GR', 'GT', 'GU', 'GW', 'GY', 'HK', 'HN', 'HR', 'HT', 'HU', 'ID', 'IE', 'IL', 'IM',
        'IN', 'IO', 'IQ', 'IR', 'IS', 'IT', 'JE', 'JM', 'JO', 'JP', 'KE', 'KG', 'KH', 'KI', 'KM', 'KN', 'KP', 'KR', 'KW', 'KY',
        'KZ', 'LA', 'LB', 'LC', 'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV', 'LY', 'MA', 'MC', 'MD', 'ME', 'MF', 'MG', 'MH', 'MK',
        'ML', 'MM', 'MN', 'MO', 'MP', 'MQ', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ', 'NA', 'NC', 'NE', 'NF', 'NG',
        'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ', 'OM', 'PA', 'PE', 'PF', 'PG', 'PH', 'PK', 'PL', 'PM', 'PN', 'PR', 'PS', 'PW',
        'PY', 'QA', 'RE', 'RO', 'RS', 'RU', 'RW', 'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI', 'SJ', 'SK', 'SL', 'SM', 'SN',
        'SO', 'SR', 'SS', 'ST', 'SV', 'SX', 'SY', 'SZ', 'TC', 'TD', 'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO', 'TR', 'TT',
        'TV', 'TW', 'TZ', 'UA', 'UG', 'US', 'UY', 'UZ', 'VA', 'VC', 'VE', 'VG', 'VI', 'VN', 'VU', 'WF', 'WS', 'XK', 'YE', 'YT',
        'ZA', 'ZM', 'ZW',
    ];

    public static function name(string $code, string $locale): string
    {
        $name = Locale::getDisplayRegion('und_'.$code, self::icu($locale));

        return is_string($name) && $name !== '' ? $name : $code;
    }

    /**
     * A lista do seletor, por ordem alfabetica da lingua.
     *
     * @return list<array{code: string, name: string}>
     */
    public static function options(string $locale): array
    {
        $options = array_map(fn (string $code): array => ['code' => $code, 'name' => self::name($code, $locale)], self::CODES);
        $collator = new Collator(self::icu($locale));
        usort($options, fn (array $a, array $b): int => (int) $collator->compare($a['name'], $b['name']));

        return $options;
    }

    private static function icu(string $locale): string
    {
        return $locale === 'pt' ? 'pt_PT' : $locale;
    }
}
