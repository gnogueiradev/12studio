<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Um parametro do pedido como texto, sem rebentar. `(string)
 * $request->query('q')` (e o `$request->string('q')`, que faz o mesmo por
 * dentro) da 500 ("Array to string conversion") com um `?q[]=x`, e deixa um
 * stack trace no log a cada pedido. Um array ou um objeto vale o valor por
 * omissao, como se o parametro nao tivesse vindo. O catalogo da montra ja
 * fazia isto (CatalogQuery, pen testing de 2026-12-09); o backoffice passou a
 * fazer na revisao de seguranca de 2026-12-10.
 */
final class QueryText
{
    /** Da query string (`?q=`). */
    public static function query(Request $request, string $key, string $default = ''): string
    {
        return self::text($request->query($key), $default);
    }

    /** Do corpo ou da query string (`$request->input`). */
    public static function input(Request $request, string $key, string $default = ''): string
    {
        return self::text($request->input($key), $default);
    }

    private static function text(mixed $value, string $default): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            default => $default,
        };
    }
}
