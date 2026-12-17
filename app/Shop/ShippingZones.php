<?php

namespace App\Shop;

/**
 * As zonas de envio, pela morada. Portugal e Espanha pagam o mesmo (os
 * portes nacionais da loja); o resto da Uniao Europeia e o resto do mundo
 * custam mais e tem o seu valor em config/shop.php (shipping.zones). Uma
 * zona sem valor fica "a combinar": nao ha sugestao e o dono decide os
 * portes com o cliente.
 *
 * As Canarias, Ceuta e Melilla tem codigo ES mas estao fora do territorio
 * aduaneiro da UE (o envio leva declaracao alfandegaria): contam como fora
 * da UE, pelo codigo postal (35xxx/38xxx Canarias, 51xxx Ceuta, 52xxx
 * Melilla).
 */
final class ShippingZones
{
    public const IBERIA = 'iberia';

    public const EU = 'eu';

    public const WORLD = 'world';

    /** Portugal e Espanha: os portes nacionais. */
    public const IBERIA_COUNTRIES = ['PT', 'ES'];

    /** Os outros estados-membros da UE (ISO 3166-1; a Grecia e GR). */
    public const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'FI', 'FR', 'GR', 'HR', 'HU',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'RO', 'SE', 'SI', 'SK',
    ];

    /** Prefixos de codigo postal espanhol fora do territorio aduaneiro da UE. */
    private const ES_OUTSIDE_CUSTOMS = ['35', '38', '51', '52'];

    /**
     * Sem pais e Portugal, como o formulario da encomenda manual o abre.
     */
    public static function zone(?string $country, ?string $postalCode = null): string
    {
        $country = strtoupper(trim((string) $country));

        if ($country === '' || $country === 'PT') {
            return self::IBERIA;
        }

        if ($country === 'ES') {
            $digits = preg_replace('/\D/', '', (string) $postalCode) ?? '';

            return strlen($digits) >= 2 && in_array(substr($digits, 0, 2), self::ES_OUTSIDE_CUSTOMS, true)
                ? self::WORLD
                : self::IBERIA;
        }

        return in_array($country, self::EU_COUNTRIES, true) ? self::EU : self::WORLD;
    }

    /**
     * Os portes da zona antes de olhar para os portes gratis, em centimos;
     * null quando a zona nao tem valor definido (a combinar).
     */
    public static function rateCents(string $zone): ?int
    {
        if ($zone === self::IBERIA) {
            return (int) config('shop.shipping.national_cents');
        }

        $cents = config("shop.shipping.zones.{$zone}.cents");

        return is_numeric($cents) ? (int) $cents : null;
    }

    /** Os portes gratis so valem em Portugal e Espanha. */
    public static function hasFreeShipping(string $zone): bool
    {
        return $zone === self::IBERIA;
    }

    public static function label(string $zone): string
    {
        return match ($zone) {
            self::IBERIA => 'Portugal e Espanha',
            self::EU => 'Resto da União Europeia',
            default => 'Fora da União Europeia',
        };
    }
}
