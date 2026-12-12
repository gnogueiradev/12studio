<?php

namespace App\Support;

/**
 * O caminho para onde mandar a pessoa depois de entrar. So passa um caminho da
 * propria loja: tudo o que possa levar a outro dominio (`//x`, `/\x`, um
 * esquema), ao backoffice ou as paginas de entrada e sair da conta fica de
 * fora, e quem chama manda a pessoa para a conta.
 */
class SafeReturnPath
{
    private const MAX_LENGTH = 255;

    /** Entrar, sair e o backoffice, com ou sem prefixo de idioma. */
    private const FORBIDDEN = '#^(?:/[a-z]{2})?/(?:admin|login|entrar|criar-conta|conta/sair)(?:[/?\#]|$)#i';

    public static function from(?string $path): ?string
    {
        if ($path === null || $path === '' || strlen($path) > self::MAX_LENGTH) {
            return null;
        }

        if ($path[0] !== '/' || str_starts_with($path, '//')) {
            return null;
        }

        // `\` e `:` (esquemas e `/\x`), e os espacos e controlos que os
        // browsers limpam antes de resolver o endereco.
        if (str_contains($path, '\\') || preg_match('#[:\x00-\x20\x7f]#', $path) === 1) {
            return null;
        }

        return preg_match(self::FORBIDDEN, $path) === 1 ? null : $path;
    }
}
