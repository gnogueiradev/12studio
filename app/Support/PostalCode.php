<?php

namespace App\Support;

/**
 * O codigo postal portugues na forma 1234-567. Quem escreve no teclado
 * numerico do iPhone nao tem o "-" (e o autofill as vezes traz um espaco):
 * "4400123" e "4400 123" sao o mesmo codigo. O resto fica como veio, para a
 * validacao recusar com a mensagem de sempre.
 */
final class PostalCode
{
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return preg_match('/^\s*(\d{4})\s*-?\s*(\d{3})\s*$/', $value, $match) === 1
            ? "{$match[1]}-{$match[2]}"
            : $value;
    }
}
