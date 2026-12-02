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
use App\Support\LocalizedUrl;
use App\Support\PriceRange;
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

        if ($shop) {
            $variants->each(fn (Variant $variant) => $variant->setRelation('product', $product));
        }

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
            'leadDays' => self::leadDays($product, $availability),
            // Com encomenda, quem leva mais do que ha pronto espera pela
            // producao: a pagina avisa com este prazo. So a quem pode comprar.
            'orderLeadDays' => $shop && $product->allow_backorder ? self::leadDays($product, 'made_to_order') : null,
            'isCustom' => $product->isCustom(),
            'images' => self::images($product),
            'colors' => $variants->pluck('color')->filter()->unique('id')->sortBy('sort_order')->values()
                ->map(fn (Color $color): array => ['id' => $color->id, 'name' => $color->translatedName($locale), 'hex' => $color->hex_color])
                ->all(),
            'materials' => $variants->pluck('material')->filter()->unique('id')->sortBy('sort_order')->values()
                ->map(fn (Material $material): array => ['id' => $material->id, 'name' => $material->translatedName($locale)])
                ->all(),
            'sizes' => $variants->pluck('size_label')->filter()->unique()->values()->all(),
            'variants' => $variants->map(fn (Variant $variant): array => self::variant($product, $variant, $shop, $forSale[$variant->id] ?? false, $alerts))->values()->all(),
            'defaultVariantId' => $default?->id,
            'personalization' => self::personalization($product, $locale ?? app()->getLocale()),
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
    private static function variant(Product $product, Variant $variant, bool $shop, bool $forSale, bool $alerts): array
    {
        $check = $shop ? Buyable::check($variant, 1, $forSale) : null;

        return [
            'id' => $variant->id,
            'colorId' => $variant->color_id,
            'materialId' => $variant->material_id,
            'size' => $variant->size_label,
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
     * O prazo que a montra promete: "1-2 dias" pronto a enviar; os dias de
     * producao declarados no produto, por encomenda. Null quando nao ha
     * nada declarado — melhor nao prometer do que prometer mal.
     *
     * @return array{int, int}|null
     */
    public static function leadDays(Product $product, string $availability): ?array
    {
        if ($availability === 'ready') {
            return self::READY_DAYS;
        }

        if ($product->production_time_days !== null && $product->production_time_days > 0) {
            $days = $product->production_time_days;

            return [$days, $days + 2];
        }

        return null;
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
     * cliente precisa para os preencher no pedido.
     *
     * @return array{fields: array<int, array<string, mixed>>, surcharge: int|null}|null
     */
    private static function personalization(Product $product, string $locale): ?array
    {
        // O JSON vem da BD: um item que nao seja um campo valido sai.
        /** @var array<int, mixed> $raw */
        $raw = (array) $product->personalization_fields;

        $fields = collect($raw)
            ->filter(fn (mixed $field): bool => is_array($field) && is_string($field['key'] ?? null) && is_string($field['label'] ?? null))
            ->map(fn (array $field): array => [
                'key' => $field['key'],
                'label' => is_string($field['label_i18n'][$locale] ?? null) && $field['label_i18n'][$locale] !== '' ? $field['label_i18n'][$locale] : $field['label'],
                'type' => ($field['type'] ?? 'text') === 'number' ? 'number' : 'text',
                'required' => (bool) ($field['required'] ?? false),
                'maxLength' => is_int($field['maxLength'] ?? null) ? $field['maxLength'] : null,
            ])
            ->values()
            ->all();

        if ($fields === []) {
            return null;
        }

        return [
            'fields' => $fields,
            'surcharge' => $product->personalization_surcharge_cents,
        ];
    }
}
