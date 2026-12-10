<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

/**
 * Texto de pesquisa normalizado: minusculas, sem acentos nem HTML. O LIKE do
 * SQLite so ignora maiusculas em ASCII, por isso "Peça" e "peca" so se
 * encontram se os dois lados passarem por aqui.
 */
final class SearchText
{
    public static function normalize(?string ...$parts): string
    {
        $text = implode(' ', array_filter($parts, fn (?string $part): bool => $part !== null && $part !== ''));
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($text))));
    }

    /**
     * As palavras de uma pesquisa, normalizadas e sem as muito curtas.
     *
     * @return array<int, string>
     */
    public static function terms(string $query): array
    {
        return array_values(array_unique(array_filter(
            explode(' ', self::normalize($query)),
            fn (string $term): bool => mb_strlen($term) >= 2,
        )));
    }

    /** Escapa os curingas do LIKE para uma pesquisa por "50%" nao apanhar tudo. */
    public static function like(string $term): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
    }

    /**
     * `coluna LIKE '%termo%'` com os curingas escapados: uma pesquisa por
     * "50%" ou "a_b" procura isso e nao "tudo" (revisao de seguranca de
     * 2026-12-10, como nas Conversas e na galeria). O ESCAPE e explicito
     * porque o SQLite nao tem caractere de escape por omissao. A coluna e
     * sempre do codigo, nunca do pedido.
     *
     * @template TBuilder of EloquentBuilder<*>|QueryBuilder
     *
     * @param  TBuilder  $query
     * @param  literal-string  $column
     * @return TBuilder
     */
    public static function whereLike(EloquentBuilder|QueryBuilder $query, string $column, string $term, string $boolean = 'and'): EloquentBuilder|QueryBuilder
    {
        $query->whereRaw($column." LIKE ? ESCAPE '\\'", [self::like($term)], $boolean);

        return $query;
    }

    /**
     * @template TBuilder of EloquentBuilder<*>|QueryBuilder
     *
     * @param  TBuilder  $query
     * @param  literal-string  $column
     * @return TBuilder
     */
    public static function orWhereLike(EloquentBuilder|QueryBuilder $query, string $column, string $term): EloquentBuilder|QueryBuilder
    {
        return self::whereLike($query, $column, $term, 'or');
    }
}
