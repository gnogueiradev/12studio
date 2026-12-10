<?php

namespace App\Mcp\Presenters;

use App\Gifts\GiftCampaignService;
use App\Mcp\McpFormat;
use App\Models\GiftCampaign;
use App\Models\GiftCampaignTier;
use App\Models\Variant;
use App\Shop\CartQuoter;
use App\Support\LisbonTime;

/**
 * Uma campanha de brinde para o MCP: horas de Lisboa ("AAAA-MM-DD HH:MM",
 * a mesma forma que o `gift_campaign_save` recebe) e dinheiro em euros e
 * centimos. Nenhum dado de cliente: so o que o dono escreveu.
 */
final class GiftCampaignPresenter
{
    /**
     * @return array{id: int, name: string, starts_at: ?string, ends_at: ?string, state: string, is_active: bool, tiers: int, delivered: int}
     */
    public static function row(GiftCampaign $campaign, int $delivered): array
    {
        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'starts_at' => LisbonTime::format($campaign->starts_at),
            'ends_at' => LisbonTime::format($campaign->ends_at),
            'state' => $campaign->state(),
            'is_active' => $campaign->is_active,
            'tiers' => (int) ($campaign->tiers_count ?? $campaign->tiers()->count()),
            'delivered' => $delivered,
        ];
    }

    /**
     * A campanha com os escaloes e, em cada variante, se hoje seria oferecida.
     *
     * @param  list<array{tier_min_cents: int, variant_id: int, label: string, reason: string}>  $unavailable
     * @return array<string, mixed>
     */
    public static function detail(GiftCampaign $campaign, array $unavailable, int $delivered): array
    {
        $campaign->load(['tiers.variants.product', 'tiers.variants.color', 'tiers.variants.material']);
        $reasons = [];

        foreach ($unavailable as $item) {
            $reasons[$item['tier_min_cents'].':'.$item['variant_id']] = $item['reason'];
        }

        return [
            ...self::row($campaign, $delivered),
            'tiers' => $campaign->tiers->map(fn (GiftCampaignTier $tier): array => [
                'min' => McpFormat::money($tier->min_cents),
                'variants' => $tier->variants->map(function (Variant $variant) use ($tier, $reasons): array {
                    $reason = $reasons[$tier->min_cents.':'.$variant->id] ?? null;

                    return [
                        'id' => $variant->id,
                        'product' => $variant->product?->name,
                        'variant' => CartQuoter::variantLabel($variant),
                        'available' => $reason === null,
                        'reason' => $reason,
                    ];
                })->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * O que o `gift_campaign_save` gravaria, antes de gravar.
     *
     * @param  list<array{min_cents: int, variant_ids: list<int>}>  $tiers
     * @return array<string, mixed>
     */
    public static function proposal(string $name, string $startsAt, string $endsAt, array $tiers): array
    {
        $variants = Variant::query()
            ->with(['product', 'color', 'material'])
            ->whereIn('id', array_merge([], ...array_column($tiers, 'variant_ids')))
            ->get()
            ->keyBy('id');

        return [
            'name' => $name,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'tiers' => array_map(fn (array $tier): array => [
                'min' => McpFormat::money($tier['min_cents']),
                'variants' => array_values(array_map(fn (int $id): array => [
                    'id' => $id,
                    'label' => ($variant = $variants->get($id)) instanceof Variant && $variant->product !== null
                        ? GiftCampaignService::label($variant)
                        : null,
                ], $tier['variant_ids'])),
            ], $tiers),
        ];
    }
}
