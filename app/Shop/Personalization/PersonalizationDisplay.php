<?php

namespace App\Shop\Personalization;

use App\Models\Product;
use Illuminate\Support\Str;

/**
 * Como a personalizacao de uma linha se mostra: o carrinho, a encomenda, o
 * email e o alerta usam todos esta classe. Nunca rebenta com chaves que o
 * produto nao tem (importacoes da Etsy, campos apagados, produto sem campos).
 */
final class PersonalizationDisplay
{
    /**
     * @param  array<array-key, mixed>  $values  chave do campo => valor guardado
     * @return list<array{label: string, value: string}>
     */
    public static function pairs(?Product $product, array $values, string $locale): array
    {
        $fields = [];

        foreach ($product !== null ? PersonalizationSchema::fields($product) : [] as $field) {
            $fields[$field['key']] = $field;
        }

        $pairs = [];

        foreach ($values as $key => $value) {
            $field = $fields[(string) $key] ?? null;
            $text = is_scalar($value)
                ? (string) $value
                : (json_encode($value, JSON_UNESCAPED_UNICODE) ?: '');

            $pairs[] = [
                'label' => $field === null ? self::formatKey((string) $key) : self::label($field, $locale),
                'value' => $field !== null && $field['type'] === 'choice' ? self::option($field, $text, $locale) : $text,
            ];
        }

        return $pairs;
    }

    /** @param  array<string, mixed>  $field */
    private static function label(array $field, string $locale): string
    {
        $translated = $field['label_i18n'][$locale] ?? null;

        return is_string($translated) && $translated !== '' ? $translated : (string) $field['label'];
    }

    /** @param  array<string, mixed>  $field */
    private static function option(array $field, string $stored, string $locale): string
    {
        foreach ($field['options'] as $option) {
            if ($option['value'] === $stored) {
                $translated = $option['label_i18n'][$locale] ?? null;

                return is_string($translated) && $translated !== '' ? $translated : $stored;
            }
        }

        return $stored;
    }

    private static function formatKey(string $key): string
    {
        return Str::of($key)->replace('_', ' ')->ucfirst()->value();
    }
}
