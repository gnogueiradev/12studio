<?php

namespace App\Shop\Personalization;

use App\Models\Product;
use App\Models\Variant;
use App\Support\VariantSizes;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * A fonte unica das regras e da normalizacao dos campos de personalizacao
 * de um produto (o JSON de products.personalization_fields).
 */
final class PersonalizationSchema
{
    public const TYPES = ['text', 'number', 'choice', 'note'];

    public const MAX_FIELDS = 5;

    public const MAX_OPTIONS = 20;

    public const DEFAULT_TEXT_LENGTH = 40;

    /** O mesmo teto do carrinho (CartService::MAX_PERSONALIZATION_LENGTH). */
    private const MAX_LENGTH = 200;

    private const MAX_LABEL = 60;

    /** Os tamanhos a que um campo se pode ligar. */
    private const MAX_SIZES = 20;

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        $field = 'personalization_fields.*';

        return [
            'personalization_fields' => ['nullable', 'array', 'max:'.self::MAX_FIELDS],
            "{$field}.key" => ['nullable', 'string', 'max:'.self::MAX_LABEL, 'regex:/^[a-z0-9_]+$/'],
            "{$field}.label" => ['required', 'string', 'min:1', 'max:'.self::MAX_LABEL],
            "{$field}.type" => ['required', 'string', 'in:'.implode(',', self::TYPES)],
            "{$field}.required" => ['nullable', 'boolean'],
            "{$field}.maxLength" => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LENGTH],
            // Opcoes e comprimento so contam no tipo a que pertencem: o que
            // ficou de um tipo anterior nao pode travar a gravacao.
            "{$field}.options" => ["exclude_unless:{$field}.type,choice", "required_if:{$field}.type,choice", 'nullable', 'array', 'min:2', 'max:'.self::MAX_OPTIONS],
            "{$field}.options.*.value" => ["exclude_unless:{$field}.type,choice", 'required', 'string', 'min:1', 'max:'.self::MAX_LABEL],
            // So nestes tamanhos (variants.size_label); vazio = em todos.
            "{$field}.sizes" => ['nullable', 'array', 'max:'.self::MAX_SIZES],
            "{$field}.sizes.*" => ['required', 'string', 'max:'.self::MAX_LABEL],
            'personalization_surcharge' => ['nullable', 'numeric', 'min:0', 'max:50'],
        ];
    }

    /**
     * O que as regras por campo nao dizem: sobretaxa sem campos que a
     * justifiquem, chaves enviadas repetidas e opcoes repetidas dentro de
     * cada campo (o `distinct` do Laravel compararia entre campos). E, a
     * editar, os tamanhos que o produto nao tem.
     *
     * Sem `personalization_fields` no pedido, a sobretaxa valida-se contra os
     * campos gravados do produto que se esta a editar.
     *
     * @param  array<string, mixed>  $input
     */
    public static function after(Validator $v, array $input, ?Product $stored = null): void
    {
        $fields = is_array($input['personalization_fields'] ?? null) ? $input['personalization_fields'] : [];
        $types = [];
        $seen = [];
        $sizes = self::knownSizes($fields, $stored);

        foreach ($fields as $i => $field) {
            if (! is_array($field)) {
                continue;
            }

            $types[] = $field['type'] ?? null;

            $key = $field['key'] ?? null;
            if (is_string($key) && $key !== '') {
                if (isset($seen[$key])) {
                    $v->errors()->add("personalization_fields.{$i}.key", trans('validation.distinct', ['attribute' => 'chave']));
                }
                $seen[$key] = true;
            }

            foreach ($sizes !== null && is_array($field['sizes'] ?? null) ? $field['sizes'] : [] as $j => $size) {
                if (is_string($size) && trim($size) !== '' && ! in_array(VariantSizes::key($size), $sizes, true)) {
                    $v->errors()->add("personalization_fields.{$i}.sizes.{$j}", 'Este produto não tem o tamanho «'.trim($size).'».');
                }
            }

            if (($field['type'] ?? null) === 'choice' && is_array($field['options'] ?? null)) {
                $values = [];
                foreach ($field['options'] as $j => $option) {
                    $value = is_array($option) && is_string($option['value'] ?? null) ? $option['value'] : null;
                    if ($value === null) {
                        continue;
                    }
                    if (isset($values[$value])) {
                        $v->errors()->add("personalization_fields.{$i}.options.{$j}.value", trans('validation.distinct', ['attribute' => 'opção']));
                    }
                    $values[$value] = true;
                }
            }
        }

        $surcharge = $input['personalization_surcharge'] ?? null;
        if (! is_numeric($surcharge) || (float) $surcharge <= 0) {
            return;
        }

        if (! array_key_exists('personalization_fields', $input)) {
            if ($stored !== null && array_filter(self::fields($stored), fn (array $f): bool => $f['type'] !== 'note') === []) {
                $v->errors()->add('personalization_surcharge', 'A sobretaxa só se aplica a produtos com pelo menos um campo de personalização que não seja uma nota. Define primeiro os campos.');
            }

            return;
        }

        if ($types !== [] && array_unique($types) === ['note']) {
            $v->errors()->add('personalization_surcharge', trans('validation.prohibited', ['attribute' => 'sobretaxa']));
        }
    }

    /**
     * A lista pronta a gravar. As chaves mantem-se (enviadas, ou herdadas do
     * campo gravado com o mesmo rotulo) ou nascem do rotulo; as traducoes
     * seguem a chave e o valor da opcao, e os tamanhos a chave: quem nao os
     * manda (um pedido antigo, o MCP) nao os perde; uma lista vazia limpa-os.
     *
     * @param  array<int, mixed>  $incoming
     * @param  array<int, mixed>  $existing
     * @return list<array<string, mixed>>
     */
    public static function normalize(array $incoming, array $existing): array
    {
        $byKey = [];
        $byLabel = [];
        foreach ($existing as $old) {
            if (is_array($old) && is_string($old['key'] ?? null)) {
                $byKey[$old['key']] = $old;
                $byLabel[self::labelKey($old['label'] ?? '')] ??= $old['key'];
            }
        }

        // As chaves enviadas ficam reservadas antes de gerar as que faltam.
        $used = [];
        foreach ($incoming as $field) {
            if (is_array($field) && is_string($field['key'] ?? null) && $field['key'] !== '') {
                $used[$field['key']] = true;
            }
        }

        $out = [];
        foreach ($incoming as $field) {
            if (! is_array($field)) {
                continue;
            }

            $label = trim((string) ($field['label'] ?? ''));
            $key = is_string($field['key'] ?? null) ? $field['key'] : '';
            if ($key === '') {
                $inherited = $byLabel[self::labelKey($label)] ?? null;
                $key = $inherited !== null && ! isset($used[$inherited])
                    ? $inherited
                    : self::freshKey($label, $used);
                $used[$key] = true;
            }

            $type = in_array($field['type'] ?? null, self::TYPES, true) ? $field['type'] : 'text';
            $old = $byKey[$key] ?? [];

            $item = [
                'key' => $key,
                'label' => $label,
                'label_i18n' => self::translations($field['label_i18n'] ?? ($old['label_i18n'] ?? [])),
                'type' => $type,
                'required' => (bool) ($field['required'] ?? false),
                'maxLength' => self::maxLength($field['maxLength'] ?? null, $type),
            ];

            if ($type === 'choice') {
                $item['options'] = self::options($field['options'] ?? [], $old['options'] ?? []);
            }

            $sizes = self::sizes(array_key_exists('sizes', $field) ? $field['sizes'] : ($old['sizes'] ?? []));
            if ($sizes !== []) {
                $item['sizes'] = $sizes;
            }

            $out[] = $item;
        }

        return $out;
    }

    /**
     * A leitura tolerante do JSON gravado: o que veio da BD pode ser antigo
     * (sem tipo) ou estragado, e nao pode rebentar a montra.
     *
     * Com uma variante, so os campos do tamanho dela: quem valida, cobra ou
     * pergunta por uma peca passa-a sempre. Sem variante vem todos (o
     * backoffice, os rotulos de uma encomenda).
     *
     * @return list<array{key: string, label: string, label_i18n: array<string, string>, type: string, required: bool, maxLength: int|null, options: list<array{value: string, label_i18n: array<string, string>}>, sizes: list<string>}>
     */
    public static function fields(Product $product, ?Variant $variant = null): array
    {
        $out = self::all($product);

        return $variant === null
            ? $out
            : array_values(array_filter($out, self::fits($product, $out, $variant)));
    }

    /**
     * As variantes de cada campo, para a pagina do produto trocar de campos
     * sem ir ao servidor: chave => ids, ou null quando vale em todas.
     *
     * @param  iterable<Variant>  $variants
     * @return array<string, list<int>|null>
     */
    public static function variantIds(Product $product, iterable $variants): array
    {
        $fields = self::all($product);
        $out = array_fill_keys(array_column($fields, 'key'), null);
        $limited = array_filter($fields, fn (array $field): bool => $field['sizes'] !== []);

        foreach ($limited as $field) {
            $out[$field['key']] = [];
        }

        if ($limited !== []) {
            $existing = self::productSizes($product);
            foreach ($variants as $variant) {
                foreach ($limited as $field) {
                    if (self::fitsSize($field['sizes'], $variant, $existing)) {
                        $out[$field['key']][] = $variant->id;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Os valores guardados sem os dos campos de outro tamanho (um carrinho de
     * antes da regra). As chaves que o produto nao tem ficam, como sempre.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function valuesFor(Product $product, Variant $variant, array $values): array
    {
        $fields = self::all($product);
        $fits = self::fits($product, $fields, $variant);
        $foreign = array_filter($fields, fn (array $field): bool => ! $fits($field));

        return array_diff_key($values, array_flip(array_column($foreign, 'key')));
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return Closure(array<string, mixed>): bool
     */
    private static function fits(Product $product, array $fields, Variant $variant): Closure
    {
        // A consulta dos tamanhos so se faz se algum campo os usar.
        $limited = array_filter($fields, fn (array $field): bool => $field['sizes'] !== []) !== [];
        $existing = $limited ? self::productSizes($product) : [];

        return fn (array $field): bool => self::fitsSize($field['sizes'], $variant, $existing);
    }

    /**
     * Sem tamanhos, ou quando nenhum deles existe no produto (mudou de nome),
     * o campo vale em todas as variantes: antes a mais do que desaparecer sem
     * ninguem dar por isso.
     *
     * @param  list<string>  $sizes
     * @param  list<string>  $existing
     */
    private static function fitsSize(array $sizes, Variant $variant, array $existing): bool
    {
        $wanted = array_intersect(array_map(VariantSizes::key(...), $sizes), $existing);

        return $wanted === [] || in_array(VariantSizes::key($variant->size_label), $wanted, true);
    }

    /**
     * Os tamanhos de todas as variantes, arquivadas incluidas, numa consulta
     * por produto (cada linha do carrinho pergunta varias vezes). A relacao
     * `variants` carregada pode trazer so as que estao a venda, e
     * arquivar o conjunto punha os campos dele na peca sozinha.
     *
     * @return list<string>
     */
    private static function productSizes(Product $product): array
    {
        return array_values(array_unique(array_map(
            VariantSizes::key(...),
            $product->loadMissing('sizeVariants')->sizeVariants->pluck('size_label')->all(),
        )));
    }

    /**
     * Os tamanhos que um campo pode levar ao editar: os do produto e os que ja
     * la estavam gravados (mudar o nome de um tamanho nao pode travar a
     * gravacao do resto). Null quando nao ha nada a conferir.
     *
     * @param  array<int, mixed>  $fields
     * @return list<string>|null
     */
    private static function knownSizes(array $fields, ?Product $stored): ?array
    {
        if ($stored === null || array_filter($fields, fn (mixed $field): bool => is_array($field) && ! empty($field['sizes'])) === []) {
            return null;
        }

        $saved = array_merge(...array_column(self::all($stored), 'sizes'), ...[[]]);

        return [...self::productSizes($stored), ...array_map(VariantSizes::key(...), $saved)];
    }

    /** @return list<array{key: string, label: string, label_i18n: array<string, string>, type: string, required: bool, maxLength: int|null, options: list<array{value: string, label_i18n: array<string, string>}>, sizes: list<string>}> */
    private static function all(Product $product): array
    {
        $out = [];
        foreach ($product->personalizationFieldList() as $field) {
            $key = (string) $field['key'];
            $type = in_array($field['type'] ?? null, self::TYPES, true) ? (string) $field['type'] : 'text';

            $options = [];
            if ($type === 'choice' && is_array($field['options'] ?? null)) {
                foreach ($field['options'] as $option) {
                    if (is_array($option) && is_string($option['value'] ?? null) && $option['value'] !== '') {
                        $options[] = ['value' => $option['value'], 'label_i18n' => self::translations($option['label_i18n'] ?? [])];
                    }
                }
            }

            $out[] = [
                'key' => $key,
                'label' => is_string($field['label'] ?? null) && $field['label'] !== '' ? $field['label'] : $key,
                'label_i18n' => self::translations($field['label_i18n'] ?? []),
                'type' => $type,
                'required' => (bool) ($field['required'] ?? false),
                'maxLength' => is_int($field['maxLength'] ?? null) ? max(1, min($field['maxLength'], self::MAX_LENGTH)) : null,
                'options' => $options,
                'sizes' => self::sizes($field['sizes'] ?? []),
            ];
        }

        return $out;
    }

    /**
     * Verdadeiro quando algum valor preenchido pertence a um campo atual do
     * produto que nao seja uma nota (as notas nunca pagam sobretaxa) e que
     * seja do tamanho da variante, quando ha uma.
     *
     * @param  array<string, mixed>  $values
     */
    public static function chargesSurcharge(Product $product, array $values, ?Variant $variant = null): bool
    {
        foreach (self::fields($product, $variant) as $field) {
            if ($field['type'] === 'note') {
                continue;
            }

            $raw = $values[$field['key']] ?? null;
            if (is_scalar($raw) && trim((string) $raw) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Os tamanhos como o dono os escreveu, sem vazios nem repetidos.
     *
     * @return list<string>
     */
    private static function sizes(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $size) {
            if (is_string($size) && trim($size) !== '') {
                $out[VariantSizes::key($size)] ??= trim($size);
            }
        }

        return array_values($out);
    }

    private static function labelKey(mixed $label): string
    {
        return mb_strtolower(trim((string) $label));
    }

    /** @param  array<string, true>  $used */
    private static function freshKey(string $label, array $used): string
    {
        $base = str_replace('-', '_', Str::slug($label, '_'));
        $base = $base !== '' ? mb_substr($base, 0, self::MAX_LABEL - 4) : 'campo';

        $key = $base;
        for ($n = 2; isset($used[$key]); $n++) {
            $key = "{$base}_{$n}";
        }

        return $key;
    }

    private static function maxLength(mixed $sent, string $type): ?int
    {
        if ($type === 'choice' || $type === 'number') {
            return null;
        }

        if (is_numeric($sent) && (int) $sent >= 1) {
            return min((int) $sent, self::MAX_LENGTH);
        }

        return $type === 'note' ? self::MAX_LENGTH : self::DEFAULT_TEXT_LENGTH;
    }

    /**
     * @param  mixed  $sent  o que veio no pedido
     * @param  mixed  $old  as opcoes ja gravadas deste campo
     * @return list<array{value: string, label_i18n: array<string, string>}>
     */
    private static function options(mixed $sent, mixed $old): array
    {
        $oldByValue = [];
        foreach (is_array($old) ? $old : [] as $option) {
            if (is_array($option) && is_string($option['value'] ?? null)) {
                $oldByValue[$option['value']] = $option;
            }
        }

        $out = [];
        foreach (is_array($sent) ? $sent : [] as $option) {
            $value = is_array($option) ? trim((string) ($option['value'] ?? '')) : '';
            if ($value === '') {
                continue;
            }
            $out[] = [
                'value' => $value,
                'label_i18n' => self::translations($option['label_i18n'] ?? ($oldByValue[$value]['label_i18n'] ?? [])),
            ];
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function translations(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_filter(
            array_map(fn (mixed $text): string => is_string($text) ? trim($text) : '', $raw),
            fn (string $text, mixed $locale): bool => is_string($locale) && $text !== '',
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
