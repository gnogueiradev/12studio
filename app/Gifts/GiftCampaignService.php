<?php

namespace App\Gifts;

use App\Models\GiftCampaign;
use App\Models\GiftCampaignTier;
use App\Models\OrderItem;
use App\Models\Variant;
use App\Shop\Buyable;
use App\Shop\CartQuoter;
use App\Support\LisbonTime;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Guardar, ligar e contar campanhas de brinde. O backoffice e o MCP chamam
 * isto com o que o SaveGiftCampaignRequest validou.
 */
class GiftCampaignService
{
    /** Pagamentos que contam como brinde entregue. */
    private const PAID = ['paid', 'partially_refunded'];

    /** Encomendas que ja nao contam, mesmo pagas. */
    private const UNDONE = ['cancelled', 'refunded'];

    /**
     * @param  array{name: string, starts_at: string, ends_at: string, is_active?: bool, tiers: array<int, array{min: string, variant_ids: array<int, int|string>}>}  $validated
     */
    public function save(array $validated, ?GiftCampaign $campaign = null): GiftCampaign
    {
        return DB::transaction(function () use ($validated, $campaign): GiftCampaign {
            $campaign ??= new GiftCampaign(['is_active' => false]);

            $campaign->fill([
                'name' => $validated['name'],
                'starts_at' => LisbonTime::parse($validated['starts_at']),
                'ends_at' => LisbonTime::parse($validated['ends_at']),
                'is_active' => (bool) ($validated['is_active'] ?? $campaign->is_active ?? false),
            ])->save();

            $campaign->tiers()->delete();

            foreach (self::normalizedTiers($validated['tiers']) as $order => $tier) {
                $campaign->tiers()->create([
                    'min_cents' => $tier['min_cents'],
                    'sort_order' => $order,
                ])->variants()->attach($tier['variant_ids']);
            }

            return $campaign->refresh();
        });
    }

    /**
     * @throws ValidationException quando as datas se sobrepoem a outra ligada
     */
    public function setActive(GiftCampaign $campaign, bool $active): GiftCampaign
    {
        if ($active) {
            $other = $this->overlapping($campaign->starts_at, $campaign->ends_at, $campaign->id);

            if ($other !== null) {
                throw ValidationException::withMessages(['is_active' => self::overlapMessage($other)]);
            }
        }

        $campaign->update(['is_active' => $active]);

        return $campaign;
    }

    /** Outra campanha ligada cujas datas tocam em [start, end). */
    public function overlapping(CarbonInterface $start, CarbonInterface $end, ?int $ignoreId = null): ?GiftCampaign
    {
        return GiftCampaign::query()
            ->where('is_active', true)
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->orderBy('starts_at')
            ->first();
    }

    public static function overlapMessage(GiftCampaign $other): string
    {
        return "As datas sobrepõem-se à campanha «{$other->name}», que está ligada. Desliga-a ou muda as datas.";
    }

    /**
     * As variantes que hoje nao seriam oferecidas, e porque (uma razao do
     * Buyable). Guardar nao as recusa: a disponibilidade muda com o tempo.
     *
     * @return list<array{tier_min_cents: int, variant_id: int, label: string, reason: string}>
     */
    public function unavailable(GiftCampaign $campaign): array
    {
        return $this->unavailableFor(self::tiersOf($campaign));
    }

    /**
     * O mesmo, para escaloes ainda por gravar (o primeiro passo do MCP).
     *
     * @param  list<array{min_cents: int, variant_ids: list<int>}>  $tiers
     * @return list<array{tier_min_cents: int, variant_id: int, label: string, reason: string}>
     */
    public function unavailableFor(array $tiers): array
    {
        $variants = Variant::query()
            ->with(['product', 'color', 'material'])
            ->whereIn('id', array_merge([], ...array_column($tiers, 'variant_ids')))
            ->get()
            ->keyBy('id');
        $forSale = Buyable::forSale($variants->values());
        $out = [];

        foreach ($tiers as $tier) {
            foreach ($tier['variant_ids'] as $variantId) {
                $variant = $variants->get($variantId);

                if ($variant === null || $variant->product === null) {
                    continue;
                }

                $check = Buyable::check($variant, 1, $forSale[$variant->id] ?? false);

                if (! $check->ok) {
                    $out[] = [
                        'tier_min_cents' => $tier['min_cents'],
                        'variant_id' => $variant->id,
                        'label' => self::label($variant),
                        'reason' => (string) $check->reason,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Os escaloes do formulario numa forma unica: minimo em centimos, sem
     * variantes repetidas e ids por ordem, escaloes do mais baixo para o mais
     * alto. E a forma que se grava, que se audita e que a confirmacao do MCP
     * assina.
     *
     * @param  array<int, array{min: string|int|float, variant_ids: array<int, int|string>}>  $tiers
     * @return list<array{min_cents: int, variant_ids: list<int>}>
     */
    public static function normalizedTiers(array $tiers): array
    {
        $out = array_map(function (array $tier): array {
            $ids = array_values(array_unique(array_map('intval', $tier['variant_ids'])));
            sort($ids);

            return ['min_cents' => Money::fromDecimal((string) $tier['min']), 'variant_ids' => $ids];
        }, $tiers);
        usort($out, fn (array $a, array $b): int => $a['min_cents'] <=> $b['min_cents']);

        return array_values($out);
    }

    /**
     * Os escaloes gravados, na forma do `normalizedTiers`.
     *
     * @return list<array{min_cents: int, variant_ids: list<int>}>
     */
    public static function tiersOf(GiftCampaign $campaign): array
    {
        return $campaign->tiers()->with('variants:id')->get()
            ->map(function (GiftCampaignTier $tier): array {
                $ids = $tier->variants->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
                sort($ids);

                return ['min_cents' => (int) $tier->min_cents, 'variant_ids' => $ids];
            })
            ->values()
            ->all();
    }

    /** Brindes em encomendas pagas e nao canceladas. */
    public function deliveredCount(GiftCampaign $campaign): int
    {
        return OrderItem::query()
            ->where('gift_campaign_id', $campaign->id)
            ->whereHas('order', fn ($query) => $query
                ->whereIn('payment_status', self::PAID)
                ->whereNotIn('status', self::UNDONE))
            ->count();
    }

    /** "Porta-chaves personalizado — Azul · PLA". */
    public static function label(Variant $variant): string
    {
        $variantLabel = CartQuoter::variantLabel($variant);

        return trim($variant->product->name.($variantLabel !== null ? ' — '.$variantLabel : ''));
    }
}
