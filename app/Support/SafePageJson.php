<?php

namespace App\Support;

/**
 * O JSON da pagina do Inertia vai dentro de um <script type="application/json">.
 *
 * Tanto o Inertia em PHP (json_encode sem flags) como o SSR em Node
 * (JSON.stringify + troca de "/") so escapam a barra: o "<" passa tal e qual.
 * Um texto com `<!--<script>` (o nome de quem escreve uma conversa, a morada
 * de uma compra, o comentario de uma avaliacao) poe o parser de HTML no
 * estado "script data double escaped", e o </script> do proprio Inertia deixa
 * de fechar o bloco: o resto do documento entra no JSON, o JSON.parse falha e
 * a pagina fica em branco a cada carregamento completo. Era o caso da ficha da
 * encomenda ou da conversa no backoffice (revisao de seguranca de 2026-12-10).
 *
 * Dentro do JSON o "<", o ">" e o "&" so podem aparecer em strings, onde
 * <, > e & valem o mesmo: trocar todos da o mesmo JSON, sem
 * nenhum caracter que o parser de HTML interprete.
 */
final class SafePageJson
{
    private const OPEN = '<script data-page=';

    private const CLOSE = '</script>';

    public static function escape(string $json): string
    {
        return strtr($json, [
            '<' => self::unicode('3c'),
            '>' => self::unicode('3e'),
            '&' => self::unicode('26'),
        ]);
    }

    /** O escape JSON de um caracter ASCII: barra invertida, "u00" e o hexadecimal. */
    private static function unicode(string $hex): string
    {
        return chr(92).'u00'.$hex;
    }

    /**
     * O corpo do SSR: `<script data-page="app" type="application/json">JSON</script><div ...>`.
     *
     * O JSON vem com todas as "/" escapadas, por isso o primeiro "</script>"
     * da string e o fim do bloco. Fora desse formato devolve-se o corpo igual.
     */
    public static function ssrBody(string $body): string
    {
        $start = strpos($body, self::OPEN);
        if ($start === false) {
            return $body;
        }

        $tagEnd = strpos($body, '>', $start);
        if ($tagEnd === false) {
            return $body;
        }

        $close = strpos($body, self::CLOSE, $tagEnd);
        if ($close === false) {
            return $body;
        }

        $json = substr($body, $tagEnd + 1, $close - $tagEnd - 1);

        return substr($body, 0, $tagEnd + 1).self::escape($json).substr($body, $close);
    }
}
