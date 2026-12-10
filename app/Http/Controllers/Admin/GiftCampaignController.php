<?php

namespace App\Http\Controllers\Admin;

use App\Gifts\GiftCampaignService;
use App\Http\Controllers\Controller;
use App\Http\Requests\GiftCampaign\SaveGiftCampaignRequest;
use App\Models\GiftCampaign;
use App\Models\GiftCampaignTier;
use App\Models\Variant;
use App\Support\LisbonTime;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * As campanhas de brinde por valor de compra. Sem `destroy`: uma campanha
 * desliga-se, e as encomendas continuam a apontar para ela.
 */
class GiftCampaignController extends Controller
{
    public function __construct(
        private GiftCampaignService $campaigns,
    ) {}

    public function index(): Response
    {
        $campaigns = GiftCampaign::query()
            ->withCount('tiers')
            ->latest('starts_at')
            ->get()
            ->map(fn (GiftCampaign $campaign): array => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'startsAt' => LisbonTime::format($campaign->starts_at),
                'endsAt' => LisbonTime::format($campaign->ends_at),
                'state' => $campaign->state(),
                'isActive' => $campaign->is_active,
                'tiers' => (int) $campaign->tiers_count,
                'delivered' => $this->campaigns->deliveredCount($campaign),
            ]);

        return Inertia::render('admin/brindes/index', [
            'campaigns' => $campaigns,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/brindes/create', [
            'variantOptions' => $this->variantOptions(),
        ]);
    }

    public function store(SaveGiftCampaignRequest $request): RedirectResponse
    {
        $campaign = $this->campaigns->save($request->campaignData());

        $this->toast('Campanha criada.');

        return to_route('admin.brindes.edit', $campaign);
    }

    public function edit(GiftCampaign $giftCampaign): Response
    {
        $giftCampaign->load('tiers.variants');

        return Inertia::render('admin/brindes/edit', [
            'campaign' => [
                'id' => $giftCampaign->id,
                'name' => $giftCampaign->name,
                'startsAt' => self::local($giftCampaign->starts_at),
                'endsAt' => self::local($giftCampaign->ends_at),
                'isActive' => $giftCampaign->is_active,
                'state' => $giftCampaign->state(),
                'delivered' => $this->campaigns->deliveredCount($giftCampaign),
                'tiers' => $giftCampaign->tiers->map(fn (GiftCampaignTier $tier): array => [
                    'min' => str_replace('.', ',', Money::toDecimal($tier->min_cents)),
                    'variantIds' => $tier->variants->pluck('id')->all(),
                ])->all(),
            ],
            'unavailable' => $this->campaigns->unavailable($giftCampaign),
            'variantOptions' => $this->variantOptions($giftCampaign),
        ]);
    }

    public function update(SaveGiftCampaignRequest $request, GiftCampaign $giftCampaign): RedirectResponse
    {
        $this->campaigns->save($request->campaignData(), $giftCampaign);

        $this->toast('Campanha atualizada.');

        return to_route('admin.brindes.edit', $giftCampaign);
    }

    /** "2027-01-10T09:00" em hora de Lisboa, para o datetime-local. */
    private static function local(CarbonInterface $at): string
    {
        return str_replace(' ', 'T', (string) LisbonTime::format($at));
    }

    /**
     * As variantes que se podem oferecer (ativas, de produtos por arquivar),
     * mais as que a campanha ja tem, mesmo arquivadas: o formulario mostra-as.
     *
     * @return list<array{id: int, label: string, archived: bool}>
     */
    private function variantOptions(?GiftCampaign $campaign = null): array
    {
        $current = $campaign === null ? [] : $campaign->tiers->flatMap->variants->pluck('id')->all();

        return array_values(Variant::query()
            ->with(['product', 'color', 'material'])
            ->whereHas('product')
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('active', true)->whereHas('product', fn ($p) => $p->where('status', '!=', 'archived')->whereNull('deleted_at')))
                ->orWhereIn('id', $current))
            ->get()
            ->sortBy(fn (Variant $variant): string => GiftCampaignService::label($variant))
            ->map(fn (Variant $variant): array => [
                'id' => $variant->id,
                'label' => GiftCampaignService::label($variant),
                'archived' => ! $variant->active || $variant->product->status === 'archived' || $variant->product->trashed(),
            ])
            ->all());
    }
}
