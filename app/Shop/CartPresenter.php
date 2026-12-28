<?php

namespace App\Shop;

use App\Gifts\GiftOffer;
use App\Models\Cart;
use App\Models\Variant;
use App\Shop\Personalization\PersonalizationDisplay;
use App\Store\ProductDetail;
use App\Support\LocalizedUrl;
use App\Support\VariantSizes;

/**
 * O carrinho com a forma que a página espera (CartData em
 * resources/js/types/shop.ts): preços em cêntimos, textos no idioma da página
 * e um `problem` por linha que já não se pode comprar. As contas são do
 * CartQuoter; aqui só se arruma o resultado.
 */
final class CartPresenter
{
    /**
     * Sem carrinho (o visitante ainda não pôs nada) devolve-se o vazio, sem
     * tocar na base de dados.
     *
     * @return array<string, mixed>
     */
    public static function make(?Cart $cart, ?string $email = null): array
    {
        if ($cart === null) {
            return self::empty();
        }

        $quote = app(CartQuoter::class)->quote($cart, $email);
        $locale = app()->getLocale();
        // O brinde tem bloco proprio: nao se muda de quantidade nem se remove.
        $paid = array_values(array_filter($quote->lines, fn (QuoteLine $line): bool => ! $line->isGift));

        return [
            'lines' => array_map(fn (QuoteLine $line): array => self::line($line, $locale), $paid),
            'count' => array_sum(array_map(fn (QuoteLine $line): int => $line->qty, $paid)),
            'subtotalCents' => $quote->subtotalCents,
            'discountCents' => $quote->discountCents,
            'shippingCents' => $quote->shippingCents,
            'totalCents' => $quote->totalCents,
            'freeShippingLeftCents' => $quote->freeShippingLeftCents,
            'promo' => $quote->promoCode === null || $quote->promoStatus === null ? null : [
                'code' => $quote->promoCode,
                'status' => $quote->promoStatus,
                'message' => $quote->promoMessage,
            ],
            'belowMinimum' => $quote->belowMinimum,
            'canCheckout' => $quote->canCheckout(),
            'gift' => self::gift($quote->gift, $locale),
        ];
    }

    /**
     * O brinde da campanha em vigor. Sem o nome da campanha: e interno.
     *
     * @return array<string, mixed>|null
     */
    private static function gift(?GiftOffer $gift, string $locale): ?array
    {
        if ($gift === null) {
            return null;
        }

        return [
            'tierMinCents' => $gift->tierMinCents,
            'nextTierMinCents' => $gift->nextTierMinCents,
            'missingCents' => $gift->missingCents,
            'needsChoice' => $gift->needsChoice,
            'chosenVariantId' => $gift->line?->variant->id,
            'chosenPersonalization' => $gift->line?->personalization,
            'line' => $gift->line === null ? null : self::line($gift->line, $locale),
            'options' => array_map(fn (Variant $variant): array => [
                'variantId' => $variant->id,
                'name' => (string) $variant->product->translated('name', $locale),
                'label' => self::variantLabel($variant, $locale),
                'image' => $variant->product->primaryImage?->url,
                'personalization' => ProductDetail::personalization($variant->product, $locale, $variant),
            ], $gift->options),
        ];
    }

    /** cor · material · tamanho, no idioma do cliente. O da encomenda e o CartQuoter::variantLabel. */
    public static function variantLabel(Variant $variant, string $locale): ?string
    {
        $label = implode(' · ', array_filter([
            $variant->color?->translatedName($locale),
            $variant->material?->translatedName($locale),
            VariantSizes::translated($variant->size_label, $locale),
        ], fn (?string $part): bool => $part !== null && $part !== ''));

        return $label === '' ? null : $label;
    }

    /**
     * Só as peças que o cabeçalho conta: o número de peças no carrinho, sem
     * calcular preços.
     */
    public static function count(?Cart $cart): int
    {
        return $cart === null ? 0 : (int) $cart->items()->sum('qty');
    }

    /**
     * @return array<string, mixed>
     */
    private static function empty(): array
    {
        return [
            'lines' => [],
            'count' => 0,
            'subtotalCents' => 0,
            'discountCents' => 0,
            'shippingCents' => 0,
            'totalCents' => 0,
            'freeShippingLeftCents' => 0,
            'promo' => null,
            'belowMinimum' => false,
            'canCheckout' => false,
            'gift' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(QuoteLine $line, string $locale): array
    {
        $variant = $line->variant;
        $product = $variant->product;

        return [
            'id' => $line->itemId,
            'variantId' => $variant->id,
            'name' => (string) $product->translated('name', $locale),
            'label' => self::variantLabel($variant, $locale),
            'href' => LocalizedUrl::path("/produtos/{$product->slug}?variante={$variant->id}", $locale),
            'image' => $line->imageUrl,
            'qty' => $line->qty,
            'maxQty' => $line->maxQty,
            'unitCents' => $line->unitCents,
            'surchargeCents' => $line->surchargeCents,
            'lineCents' => $line->lineCents,
            'personalization' => self::personalization($line, $locale),
            'personalizationEdit' => self::personalizationEdit($line, $locale),
            'mode' => $line->mode,
            'leadDays' => $line->leadDays,
            // Uma quantidade fora do intervalo não chega a ficar guardada;
            // se chegar, o cliente vê o mesmo que num excesso de stock.
            'problem' => $line->problem === Buyable::BAD_QTY ? Buyable::OVER_STOCK : $line->problem,
            'isGift' => $line->isGift,
        ];
    }

    /**
     * O que o "Editar" da linha precisa: os campos do produto e o que está
     * guardado, por chave. Null no brinde (escolhe-se no próprio cartão), no
     * que já não se pode comprar e nos produtos sem campos.
     *
     * @return array{fields: array<int, array<string, mixed>>, values: object}|null
     */
    private static function personalizationEdit(QuoteLine $line, string $locale): ?array
    {
        if ($line->isGift || $line->problem !== null) {
            return null;
        }

        $schema = ProductDetail::personalization($line->variant->product, $locale, $line->variant);

        return $schema === null ? null : [
            'fields' => $schema['fields'],
            // Objeto mesmo vazio: um array vazio chegava ao browser como [].
            'values' => (object) ($line->personalization ?? []),
        ];
    }

    /**
     * Cada valor guardado com o rótulo do campo no idioma da página; um
     * campo que o produto já não tem mostra-se pela chave.
     *
     * @return list<array{label: string, value: string}>
     */
    private static function personalization(QuoteLine $line, string $locale): array
    {
        return PersonalizationDisplay::pairs($line->variant->product, $line->personalization ?? [], $locale);
    }
}
