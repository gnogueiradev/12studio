<?php

namespace App\Gifts;

use App\Models\Cart;
use App\Models\GiftCampaign;
use App\Models\GiftCampaignTier;
use App\Models\Product;
use App\Models\Variant;
use App\Shop\Buyable;
use App\Shop\CartQuoter;
use App\Shop\LeadTime;
use App\Shop\Personalization\PersonalizationSchema;
use App\Shop\QuoteLine;
use App\Store\ProductDetail;

/**
 * Que brinde cabe a um carrinho. Tudo sai da BD: a campanha em vigor, os
 * escaloes, a disponibilidade de cada variante (as regras do Buyable) e a
 * escolha guardada no carrinho — que so vale se estiver no escalao atingido.
 */
class GiftResolver
{
    public function __construct(
        private readonly LeadTime $leadTime,
    ) {}

    /**
     * @param  int  $baseCents  pecas que contam menos o desconto
     * @param  array<int, int>  $takenByVariant  unidades por variante ja nas linhas pagas
     */
    public function resolve(Cart $cart, int $baseCents, array $takenByVariant): ?GiftOffer
    {
        $campaign = GiftCampaign::current();

        if ($campaign === null) {
            return null;
        }

        $tiers = $campaign->tiers()->with([
            'variants.product' => fn ($query) => $query->with([...Product::withTranslations(), 'primaryImage']),
            'variants.color',
            'variants.material',
        ])->get();

        $forSale = Buyable::forSale($tiers->flatMap->variants);

        /** @var array<int, list<Variant>> $available por id do escalao */
        $available = [];
        foreach ($tiers as $tier) {
            $available[$tier->id] = array_values($tier->variants
                ->filter(fn (Variant $variant): bool => Buyable::check(
                    $variant, 1, $forSale[$variant->id] ?? false, $takenByVariant[$variant->id] ?? 0,
                )->ok)
                ->sortBy([fn (Variant $x, Variant $y): int => [$x->product->sort_order, $x->id] <=> [$y->product->sort_order, $y->id]])
                ->all());
        }

        $withOptions = $tiers->filter(fn (GiftCampaignTier $tier): bool => $available[$tier->id] !== []);
        $reached = $withOptions->filter(fn (GiftCampaignTier $tier): bool => $tier->min_cents <= $baseCents)->sortByDesc('min_cents')->first();
        $next = $withOptions->filter(fn (GiftCampaignTier $tier): bool => $tier->min_cents > $baseCents)->sortBy('min_cents')->first();

        $options = $reached === null ? [] : $available[$reached->id];
        $chosen = $this->chosen($cart, $options);
        $personalization = $chosen === null ? null : $this->personalizationFor($cart, $chosen);
        $line = $chosen === null || $personalization === false
            ? null
            : $this->line($chosen, $personalization, $campaign->id, $takenByVariant[$chosen->id] ?? 0);

        return new GiftOffer(
            campaignId: $campaign->id,
            tierMinCents: $reached?->min_cents,
            options: $options,
            line: $line,
            nextTierMinCents: $next?->min_cents,
            missingCents: $next === null ? 0 : $next->min_cents - $baseCents,
            needsChoice: $reached !== null && $line === null,
        );
    }

    /**
     * A escolha guardada, se estiver nas opcoes; uma unica opcao sem
     * personalizacao escolhe-se sozinha.
     *
     * @param  list<Variant>  $options
     */
    private function chosen(Cart $cart, array $options): ?Variant
    {
        foreach ($options as $option) {
            if ($option->id === $cart->gift_variant_id) {
                return $option;
            }
        }

        if (count($options) === 1 && PersonalizationSchema::fields($options[0]->product, $options[0]) === []) {
            return $options[0];
        }

        return null;
    }

    /**
     * A personalizacao guardada para o brinde, so com as chaves que esta
     * variante tem; `false` se falta um campo obrigatorio.
     *
     * @return array<string, string>|false|null
     */
    private function personalizationFor(Cart $cart, Variant $variant): array|false|null
    {
        $saved = is_array($cart->gift_personalization) ? $cart->gift_personalization : [];
        $clean = [];

        foreach (PersonalizationSchema::fields($variant->product, $variant) as $field) {
            $key = $field['key'];
            $value = is_scalar($saved[$key] ?? null) ? (string) $saved[$key] : '';

            if ($value === '') {
                if ($field['required']) {
                    return false;
                }

                continue;
            }

            $clean[$key] = $value;
        }

        return $clean === [] ? null : $clean;
    }

    /**
     * @param  array<string, string>|null  $personalization
     */
    private function line(Variant $variant, ?array $personalization, int $campaignId, int $alsoInCart): QuoteLine
    {
        $check = Buyable::check($variant, 1, true, $alsoInCart);

        return new QuoteLine(
            itemId: 0,
            variant: $variant,
            productName: $variant->product->name,
            variantLabel: CartQuoter::variantLabel($variant),
            sku: $variant->sku,
            qty: 1,
            maxQty: 1,
            unitCents: 0,
            surchargeCents: 0,
            lineCents: 0,
            vatRate: $variant->product->vat_rate,
            personalization: $personalization,
            mode: $check->mode,
            imageUrl: $variant->product->primaryImage?->url,
            leadDays: match ($check->mode) {
                null => null,
                'in_stock' => ProductDetail::READY_DAYS,
                default => $this->leadTime->forVariant($variant, 1),
            },
            problem: null,
            isGift: true,
            giftCampaignId: $campaignId,
        );
    }
}
