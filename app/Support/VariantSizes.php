<?php

namespace App\Support;

/**
 * Os tamanhos de um produto, que vivem como texto livre em
 * `variants.size_label`.
 *
 * Nao ha tabela de tamanhos de proposito: o tamanho e o que o dono escreveu na
 * variante, e o grupo "10cm" sao as variantes que dizem 10cm. A chave e o que
 * torna isso fiavel — o mesmo tamanho escrito com outra caixa ou com um espaco
 * a mais continua a ser o mesmo grupo.
 *
 * Comparacao em PHP e nao em SQL: o LOWER() do SQLite so conhece ASCII, e
 * "MÉDIO" ficava longe de "médio".
 */
final class VariantSizes
{
    /** Sem espacos nas pontas, em minusculas. Sem tamanho e ''. */
    public static function key(?string $label): string
    {
        return mb_strtolower(trim((string) $label));
    }

    /**
     * O tamanho no idioma da montra, pelo lang/{idioma}/sizes.php. O que la
     * nao estiver fica como o dono o escreveu. Procura-se na lista inteira e
     * nao com trans("sizes.$key"): o ponto de "1.5 cm" partia a chave. Sem
     * idioma de recurso, que e o ingles e traduzia a pagina portuguesa.
     */
    public static function translated(?string $label, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();

        if ($label === null || $locale === config('locales.default')) {
            return $label;
        }

        $names = app('translator')->get('sizes', [], $locale, false);
        $name = is_array($names) ? ($names[self::key($label)] ?? null) : null;

        return is_string($name) ? $name : $label;
    }
}
