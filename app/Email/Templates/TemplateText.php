<?php

namespace App\Email\Templates;

use Illuminate\Validation\ValidationException;

/**
 * O texto que o dono escreve: paragrafos, `**negrito**` e variaveis
 * `{{nome}}` ou `{{nome|recurso}}`. Nada mais.
 *
 * As variaveis trocam-se primeiro por marcadores (`\0N\0`), para que o valor
 * nunca passe pelo escape do template, pelo negrito nem pela divisao em
 * paragrafos: entra no fim, ja escapado. Assim um nome `**Ze**` fica com os
 * asteriscos e um `<b>` fica como texto.
 */
final class TemplateText
{
    /** `{{nome}}` ou `{{nome|recurso}}`; o recurso sem `{`, `}` nem `|`. */
    private const TOKEN = '/\{\{([a-z_]+)(?:\|([^{}|]*))?\}\}/';

    private const PLACEHOLDER = '/\x00(\d+)\x00/';

    private const BOLD = '/\*\*(?=\S)(.+?)(?<=\S)\*\*/s';

    private const MAX_FALLBACK = 40;

    /** Espacos que se cortam nas pontas de cada linha (nunca o `\0` dos marcadores). */
    private const LINE_TRIM = " \t\x0B\f";

    /**
     * @param  list<string>  $allowed
     *
     * @throws ValidationException
     */
    public static function validate(string $text, array $allowed, string $field): void
    {
        preg_match_all(self::TOKEN, $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        foreach ($matches as $match) {
            if (! in_array($match[1], $allowed, true)) {
                throw ValidationException::withMessages([
                    $field => "A variável {{{$match[1]}}} não existe neste email. Usa uma das da lista.",
                ]);
            }

            if ($match[2] !== null && (str_contains($match[2], "\n") || str_contains($match[2], "\r"))) {
                throw ValidationException::withMessages([
                    $field => "O texto de recurso de {{{$match[1]}}} tem de caber numa só linha.",
                ]);
            }

            if ($match[2] !== null && mb_strlen($match[2]) > self::MAX_FALLBACK) {
                throw ValidationException::withMessages([
                    $field => "O texto de recurso de {{{$match[1]}}} tem no máximo ".self::MAX_FALLBACK.' caracteres.',
                ]);
            }
        }

        $rest = (string) preg_replace(self::TOKEN, '', $text);

        if (str_contains($rest, '{{') || str_contains($rest, '}}')) {
            throw ValidationException::withMessages([
                $field => 'Há chavetas por fechar ou mal escritas. Uma variável escreve-se {{nome}} ou {{nome|texto de recurso}}.',
            ]);
        }
    }

    /**
     * Paragrafos `<p>` na coluna 0, linhas juntas com `<br>\n`, paragrafos
     * separados por `\n\n`. Tudo escapado; so o `**` do template vira negrito.
     *
     * @param  array<string, string>  $values
     * @param  array<string, string>  $fallbacks
     */
    public static function html(string $text, array $values, array $fallbacks): string
    {
        [$text, $tokens] = self::tokenize($text);

        $paragraphs = array_map(function (array $lines): string {
            $html = (string) preg_replace(self::BOLD, '<strong>$1</strong>', implode("<br>\n", $lines));

            return "<p>{$html}</p>";
        }, self::paragraphs(e($text)));

        return self::substitute(
            implode("\n\n", $paragraphs),
            $tokens,
            fn (string $value): string => e(self::oneLine($value)),
            $values,
            $fallbacks,
        );
    }

    /**
     * Uma linha so, para o assunto: sem HTML, sem `**` e sem quebras.
     *
     * @param  array<string, string>  $values
     * @param  array<string, string>  $fallbacks
     */
    public static function line(string $text, array $values, array $fallbacks): string
    {
        [$text, $tokens] = self::tokenize($text);

        $text = (string) preg_replace(self::BOLD, '$1', $text);
        $text = self::substitute($text, $tokens, fn (string $value): string => $value, $values, $fallbacks);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * O texto simples: os `**` ficam (como no markdown de hoje), as linhas
     * mantem-se e os paragrafos separam-se por uma linha em branco.
     *
     * @param  array<string, string>  $values
     * @param  array<string, string>  $fallbacks
     */
    public static function plain(string $text, array $values, array $fallbacks): string
    {
        [$text, $tokens] = self::tokenize($text);

        $paragraphs = array_map(fn (array $lines): string => implode("\n", $lines), self::paragraphs($text));

        return self::substitute(
            implode("\n\n", $paragraphs),
            $tokens,
            fn (string $value): string => $value,
            $values,
            $fallbacks,
        );
    }

    /**
     * So as variaveis, com os mesmos recursos: o resto do texto fica como
     * esta (sem paragrafos, sem negrito, sem escape, com as linhas). E o que
     * as seccoes de um layout recebem. Com `$escape`, cada valor entra
     * escapado (o texto de uma seccao `text` ja e HTML); sem ele entra tal
     * como e, que o renderizador escapa depois. Um valor nunca parte linhas.
     *
     * @param  array<string, string>  $values
     * @param  array<string, string>  $fallbacks
     */
    public static function variables(string $text, array $values, array $fallbacks, bool $escape = false): string
    {
        [$text, $tokens] = self::tokenize($text);

        return self::substitute(
            $text,
            $tokens,
            // Sem voltar a escapar entidades: o recurso escrito numa seccao
            // `text` ja vem em HTML (`&amp;`).
            fn (string $value): string => $escape ? e(self::oneLine($value), false) : self::oneLine($value),
            $values,
            $fallbacks,
        );
    }

    /**
     * Troca as variaveis por marcadores e normaliza as quebras de linha.
     *
     * @return array{0: string, 1: list<array{name: string, fallback: string|null}>}
     */
    private static function tokenize(string $text): array
    {
        $text = str_replace(["\x00", "\r\n", "\r"], ['', "\n", "\n"], $text);
        $tokens = [];

        $text = (string) preg_replace_callback(self::TOKEN, function (array $match) use (&$tokens): string {
            $tokens[] = ['name' => (string) $match[1], 'fallback' => $match[2]];

            return "\x00".(count($tokens) - 1)."\x00";
        }, $text, flags: PREG_UNMATCHED_AS_NULL);

        return [$text, $tokens];
    }

    /**
     * Linhas com so espacos contam como em branco; uma ou mais linhas em
     * branco separam paragrafos.
     *
     * @return list<list<string>>
     */
    private static function paragraphs(string $text): array
    {
        $paragraphs = [];
        $current = [];

        foreach (explode("\n", $text) as $line) {
            $line = trim($line, self::LINE_TRIM);

            if ($line === '') {
                if ($current !== []) {
                    $paragraphs[] = $current;
                    $current = [];
                }

                continue;
            }

            $current[] = $line;
        }

        if ($current !== []) {
            $paragraphs[] = $current;
        }

        return $paragraphs;
    }

    /**
     * @param  list<array{name: string, fallback: string|null}>  $tokens
     * @param  callable(string): string  $format
     * @param  array<string, string>  $values
     * @param  array<string, string>  $fallbacks
     */
    private static function substitute(string $text, array $tokens, callable $format, array $values, array $fallbacks): string
    {
        return (string) preg_replace_callback(self::PLACEHOLDER, function (array $match) use ($tokens, $format, $values, $fallbacks): string {
            $token = $tokens[(int) $match[1]] ?? null;

            return $token === null ? '' : $format(self::resolve($token, $values, $fallbacks));
        }, $text);
    }

    /**
     * O valor; se estiver vazio, o recurso escrito no template; senao, o do
     * catalogo.
     *
     * @param  array{name: string, fallback: string|null}  $token
     * @param  array<string, string>  $values
     * @param  array<string, string>  $fallbacks
     */
    private static function resolve(array $token, array $values, array $fallbacks): string
    {
        $value = $values[$token['name']] ?? '';

        if (trim($value) !== '') {
            return $value;
        }

        return $token['fallback'] ?? (string) ($fallbacks[$token['name']] ?? '');
    }

    /** Um valor no HTML nunca abre paragrafos (nem fecha o bloco HTML do markdown). */
    private static function oneLine(string $value): string
    {
        return (string) preg_replace('/\s*[\r\n]+\s*/', ' ', $value);
    }
}
