<?php

namespace App\Email\Locale;

use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Variant;

/**
 * O nome de um produto num email, na lingua do email.
 *
 * - Nas automacoes e nas campanhas (o produto de hoje): a traducao, ou o
 *   portugues quando nao ha (`HasTranslations::translated`).
 * - Nas encomendas e nos checkouts (o nome ficou registado na compra): a
 *   traducao, so se o produto ainda existir e a lingua nao for a de omissao;
 *   senao, o nome do registo. Nunca o portugues de hoje em vez do registado.
 *
 * Os nomes das variantes (tamanho, cor) ficam como estao, em portugues.
 */
final class ProductNames
{
    public static function of(Product $product, string $locale): string
    {
        return (string) $product->translated('name', $locale);
    }

    public static function forOrderItem(OrderItem $item, string $locale): string
    {
        return self::recorded($item->product_name, $item->variant_id, $locale);
    }

    /** O nome registado (encomenda, checkout) da variante `$variantId`. */
    public static function recorded(string $recorded, ?int $variantId, string $locale): string
    {
        if (MailLocale::isDefault($locale) || $variantId === null) {
            return $recorded;
        }

        // A relacao da variante traz tambem os produtos apagados (`withTrashed`):
        // um produto apagado ja nao existe, e fica o nome do registo.
        $product = Variant::query()->with('product')->find($variantId)?->product;

        if ($product === null || $product->trashed()) {
            return $recorded;
        }

        return $product->translation('name', $locale) ?? $recorded;
    }
}
