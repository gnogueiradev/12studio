<?php

namespace App\Store;

use App\Automations\Automations;
use App\Automations\BackInStockAutomation;
use App\Models\Category;
use App\Models\Color;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Variant;
use App\Shop\Buyable;
use App\Shop\CartService;
use App\Shop\LeadTime;
use App\Shop\Personalization\PersonalizationSchema;
use App\Support\LocalizedUrl;
use App\Support\PriceRange;
use App\Support\VariantSizes;
use Illuminate\Support\Collection;

/**
 * A pagina de um produto na montra. Como o ProductCard: campos escolhidos a
 * mao, sem custos, gramagem nem tempos. De cada variante o cliente ve o
 * preco, se ha para entrega imediata e, a quem pode comprar, se a pode
 * comprar. So a quem pode comprar o stock aparece, e nunca acima do limite
 * geral do carrinho: como teto da quantidade (`buy.maxQty`) e como o que esta
 * pronto a enviar (`buy.ready`). Com as compras desligadas a pagina fica como
 * sempre foi, sem nada disto.
 */
final class ProductDetail
{
    /** Prazo de quem tem em stock: o texto "1-2 dias uteis" da montra. */
    public const READY_DAYS = [1, 2];

    /** O `buy` de quem nao pode comprar: igual para todas, sem stock. */
    private const NOT_BUYING = ['ok' => false, 'mode' => null, 'maxQty' => null, 'ready' => 0];

    /**
     * @return array<int|string, mixed>
     */
    public static function with(): array
    {
        return [
            ...Product::withTranslations(),
            'category' => fn ($query) => $query->with(Category::withTranslations()),
            'images',
            'variants' => fn ($query) => $query->visibleInStore()->with(['color', 'material'])->orderByDesc('is_default')->orderBy('id'),
        ];
    }

    /**
     * @param  bool  $shop  este visitante pode comprar (ShopGate::allows)
     * @return array<string, mixed>
     */
    public static function make(Product $product, ?string $locale = null, bool $shop = false): array
    {
        /** @var Collection<int, Variant> $variants */
        $variants = $product->variants;
        $availability = ProductCard::availability($product, $variants);
        $default = $variants->firstWhere('is_default', true) ?? $variants->first();
        // "Esta a venda?" numa so consulta para as variantes todas, e so a
        // quem pode comprar; o Buyable le o produto de cada variante, que ja
        // esta aqui.
        $forSale = $shop ? Buyable::forSale($variants) : [];

        // O Buyable e o LeadTime leem o produto de cada variante: e este, sem
        // ir a base de dados.
        $variants->each(fn (Variant $variant) => $variant->setRelation('product', $product));

        // O "Avisa-me" so com a automacao ligada: desligada, nao se guardam
        // emails que nunca iam receber nada.
        $alerts = $shop && app(Automations::class)->enabled(BackInStockAutomation::KEY);

        return [
            'id' => $product->id,
            'name' => (string) $product->translated('name', $locale),
            'slug' => $product->slug,
            'href' => LocalizedUrl::path('/produtos/'.$product->slug, $locale),
            'description' => (string) $product->translated('description', $locale),
            'category' => $product->category === null ? null : [
                'name' => $product->category->translated('name', $locale),
                'href' => LocalizedUrl::path('/categoria/'.$product->category->slug, $locale),
            ],
            'price' => PriceRange::of($variants)->toArray(),
            'availability' => $availability,
            'leadDays' => $availability === 'ready' ? self::READY_DAYS : self::orderLead($product, $default),
            // Com encomenda, quem leva mais do que ha pronto espera pela
            // producao: a pagina avisa com este prazo. So a quem pode comprar.
            'orderLeadDays' => $shop && $product->allow_backorder ? self::orderLead($product, $default) : null,
            'isCustom' => $product->isCustom(),
            'images' => self::images($product),
            'colors' => $variants->pluck('color')->filter()->unique('id')->sortBy('sort_order')->values()
                ->map(fn (Color $color): array => ['id' => $color->id, 'name' => $color->translatedName($locale), 'hex' => $color->hex_color])
                ->all(),
            'materials' => $variants->pluck('material')->filter()->unique('id')->sortBy('sort_order')->values()
                ->map(fn (Material $material): array => ['id' => $material->id, 'name' => $material->translatedName($locale)])
                ->all(),
            'sizes' => $variants->pluck('size_label')->filter()
                ->map(fn (string $size): string => (string) VariantSizes::translated($size, $locale))
                ->unique()->values()->all(),
            'variants' => $variants->map(fn (Variant $variant): array => self::variant($product, $variant, $shop, $forSale[$variant->id] ?? false, $alerts, $locale))->values()->all(),
            'defaultVariantId' => $default?->id,
            'personalization' => self::personalizationByVariant($product, $variants, $locale ?? app()->getLocale()),
        ];
    }

    /**
     * Uma variante. A quem pode comprar, o `buy` e se a variante aceita o
     * "Avisa-me quando voltar" (`notifyWhenBack`: com a automacao ligada,
     * esgotada, de um produto de stock sem encomenda, o `SOLD_OUT` do
     * Buyable).
     *
     * @return array<string, mixed>
     */
    private static function variant(Product $product, Variant $variant, bool $shop, bool $forSale, bool $alerts, ?string $locale): array
    {
        $check = $shop ? Buyable::check($variant, 1, $forSale) : null;
        // A tabela de prazos por quantidade, de 1 ao teto do carrinho: o
        // seletor escolhe dela, sem fazer contas. So a quem pode comprar, e
        // so onde ha producao — por encomenda, ou acima do stock com encomenda.
        $leadByQty = $check !== null && $check->ok && ($product->fulfillment_mode === 'made_to_order' || $product->allow_backorder)
            ? app(LeadTime::class)->byQuantity($variant, (int) config('shop.cart.max_qty'))
            : null;

        return [
            'id' => $variant->id,
            'colorId' => $variant->color_id,
            'materialId' => $variant->material_id,
            'size' => VariantSizes::translated($variant->size_label, $locale),
            'price' => $variant->price_cents,
            'compareAt' => $variant->isOnSale() ? $variant->compare_at_cents : null,
            'ready' => $product->fulfillment_mode === 'in_stock' && $variant->available_stock > 0,
            'specs' => array_filter([
                'length' => $variant->length_mm,
                'width' => $variant->width_mm,
                'height' => $variant->height_mm,
                'weight' => $variant->product_weight_grams,
            ], fn (?int $value): bool => $value !== null && $value > 0),
            'buy' => $check === null ? self::NOT_BUYING : self::buy($variant, $check),
            'leadByQty' => $leadByQty,
            'notifyWhenBack' => $alerts && $check !== null && $check->reason === Buyable::SOLD_OUT,
        ];
    }

    /**
     * Se a variante vai para o carrinho, e como. O teto da quantidade e o
     * do seletor; de resto quem decide e o Buyable, como no carrinho.
     * `ready` e o que ha para enviar ja (ate ao limite geral): acima disso,
     * com encomenda, a linha toda passa a ser feita por encomenda, e a
     * pagina avisa antes de se adicionar.
     *
     * @return array{ok: bool, mode: string|null, maxQty: int|null, ready: int}
     */
    private static function buy(Variant $variant, Buyable $check): array
    {
        $ready = $check->ok && $variant->product->fulfillment_mode === 'in_stock'
            ? min(max(0, $variant->available_stock), (int) config('shop.cart.max_qty'))
            : 0;

        return ['ok' => $check->ok, 'mode' => $check->mode, 'maxQty' => $check->maxQty, 'ready' => $ready];
    }

    /**
     * O prazo de uma peca por encomenda: o da variante predefinida, com o
     * LeadTime (igual aos dias de producao + 2 quando a variante nao tem os
     * dados dos pratos). Sem variante a venda, os dias declarados no produto.
     * Null quando nao ha nada declarado — melhor nao prometer do que
     * prometer mal.
     *
     * @return array{int, int}|null
     */
    private static function orderLead(Product $product, ?Variant $default): ?array
    {
        if ($default !== null) {
            return app(LeadTime::class)->forVariant($default, 1);
        }

        $days = $product->production_time_days;

        return $days !== null && $days > 0 ? [$days, $days + 2] : null;
    }

    /**
     * Todas as fotos, a principal primeiro, com a cor ou a variante a que
     * pertencem — a galeria troca para as da cor escolhida.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function images(Product $product): array
    {
        return $product->images
            ->sortBy([['is_primary', 'desc'], ['sort_order', 'asc']])
            ->values()
            ->map(fn (ProductImage $image): array => [
                'id' => $image->id,
                'colorId' => $image->color_id,
                'variantId' => $image->variant_id,
                ...$image->responsive($product->name),
            ])
            ->all();
    }

    /**
     * Os campos de personalizacao (nome gravado, numero...): so o que o
     * cliente precisa para os preencher no pedido. Com uma variante, so os do
     * tamanho dela.
     *
     * @return array{fields: array<int, array<string, mixed>>, surcharge: int|null}|null
     */
    public static function personalization(Product $product, string $locale, ?Variant $variant = null): ?array
    {
        // A leitura tolerante do esquema: tipo desconhecido vira texto e o
        // que estiver estragado na BD sai.
        $schema = PersonalizationSchema::fields($product, $variant);
        $colors = self::optionColors($schema);
        $fields = array_map(fn (array $field): array => [
            'key' => $field['key'],
            'label' => $field['label_i18n'][$locale] ?? $field['label'],
            'type' => $field['type'],
            'required' => $field['required'],
            // A nota tem sempre teto: o do carrinho, se o campo nao trouxer.
            'maxLength' => $field['maxLength'] ?? ($field['type'] === 'note' ? CartService::MAX_PERSONALIZATION_LENGTH : null),
            // O `value` e o texto portugues que fica gravado; so a etiqueta se traduz.
            // O `hex` so vai quando a opcao tem o nome de uma cor da loja.
            'options' => array_map(fn (array $option): array => array_filter([
                'value' => $option['value'],
                'label' => $option['label_i18n'][$locale] ?? $option['value'],
                'hex' => $colors->get(self::colorKey($option['value']))?->hex_color,
            ], fn (?string $part): bool => $part !== null), $field['options']),
        ], $schema);

        if ($fields === []) {
            return null;
        }

        return [
            'fields' => $fields,
            'surcharge' => $product->personalization_surcharge_cents,
        ];
    }

    /**
     * A personalizacao da pagina: todos os campos, cada um com as variantes a
     * que pertence (null = todas), para mudarem com o tamanho escolhido.
     *
     * @param  Collection<int, Variant>  $variants
     * @return array{fields: array<int, array<string, mixed>>, surcharge: int|null}|null
     */
    private static function personalizationByVariant(Product $product, Collection $variants, string $locale): ?array
    {
        $personalization = self::personalization($product, $locale);

        if ($personalization === null) {
            return null;
        }

        $ids = PersonalizationSchema::variantIds($product, $variants);
        $personalization['fields'] = array_map(
            fn (array $field): array => [...$field, 'variantIds' => $ids[$field['key']] ?? null],
            $personalization['fields'],
        );

        return $personalization;
    }

    /**
     * As cores da loja, pelo nome, para uma opcao chamada "Rosa" mostrar a cor
     * e nao so a palavra. Vem todas (sao poucas) e comparam-se em PHP: as
     * maiusculas contam de forma diferente em cada base de dados. Sem campos
     * de escolha nao ha consulta.
     *
     * @param  list<array<string, mixed>>  $schema
     * @return Collection<string, Color>
     */
    private static function optionColors(array $schema): Collection
    {
        if (! in_array('choice', array_column($schema, 'type'), true)) {
            return new Collection;
        }

        return Color::query()->get()->toBase()
            ->keyBy(fn (Color $color): string => self::colorKey($color->name));
    }

    private static function colorKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
