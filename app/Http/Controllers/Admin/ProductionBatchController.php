<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FilamentSpool;
use App\Models\OrderItem;
use App\Models\PrinterProfile;
use App\Models\ProductionBatch;
use App\Services\FilamentStock;
use App\Services\PricingSettings;
use App\Support\LisbonTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProductionBatchController extends Controller
{
    public function index(FilamentStock $stock): Response
    {
        $items = $this->availableItems()->with(['order', 'variant.color', 'variant.material'])->oldest()->get()
            ->sortBy(fn (OrderItem $item): string => $item->order->promised_ship_on?->format('Y-m-d') ?? '9999-12-31');
        $reserved = $stock->reservations();
        $batches = ProductionBatch::query()->with(['items.order', 'items.variant', 'filamentSpool'])
            ->whereNull('completed_at')->orderBy('scheduled_at')->get();
        $recent = ProductionBatch::query()->with(['items.order', 'items.variant', 'filamentSpool'])
            ->whereNotNull('completed_at')->latest('completed_at')->paginate(15);

        return Inertia::render('admin/producao/lotes', [
            'groups' => $items->groupBy(fn (OrderItem $item): string => $this->materialKey($item))
                ->map(fn ($group): array => [
                    'key' => $this->materialKey($group->first()),
                    'material' => $group->first()->variant?->material?->name,
                    'color' => $group->first()->variant?->color?->name,
                    'items' => $group->map(fn (OrderItem $item): array => $this->item($item))->values()->all(),
                ])->values()->all(),
            'printers' => PrinterProfile::query()->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'spools' => $stock->spools()->map(fn (FilamentSpool $spool): array => $stock->row($spool, $reserved[$spool->id] ?? 0)),
            'planned' => $batches->map(fn (ProductionBatch $batch): array => $this->batch($batch))->all(),
            'recent' => $recent->through(fn (ProductionBatch $batch): array => $this->batch($batch)),
        ]);
    }

    public function store(Request $request, PricingSettings $pricing, FilamentStock $stock): RedirectResponse
    {
        $data = $request->validate([
            'printer_id' => ['required', 'integer'],
            'spool_id' => ['nullable', 'integer'],
            'item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'item_ids.*' => ['required', 'integer', 'distinct'],
            'scheduled_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'estimated_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
        ]);

        $batch = DB::transaction(function () use ($data, $pricing, $stock): ProductionBatch {
            $printer = PrinterProfile::query()->where('active', true)->lockForUpdate()->find((int) $data['printer_id']);
            if ($printer === null) {
                throw ValidationException::withMessages(['printer_id' => 'Seleciona uma impressora ativa.']);
            }

            // Bloqueia os artigos pela mesma ordem antes de reservar o lote.
            $items = $this->availableItems()->whereKey($data['item_ids'])->orderBy('id')->lockForUpdate()
                ->with(['variant.color', 'variant.material'])->get();
            if ($items->count() !== count($data['item_ids'])) {
                throw ValidationException::withMessages(['item_ids' => 'Pelo menos um artigo já está noutro lote ou saiu da produção.']);
            }

            $first = $items->firstOrFail();
            $material = $first->variant?->material;
            $color = $first->variant?->color;
            if ($items->count() > 1 && ($material === null || $color === null
                || $items->contains(fn (OrderItem $item): bool => $this->materialKey($item) !== $this->materialKey($first)))) {
                throw ValidationException::withMessages(['item_ids' => 'Agrupa apenas artigos com o mesmo material e cor. Planeia artigos sem estes dados individualmente.']);
            }

            $minutes = $items->map(fn (OrderItem $item): ?int => $this->estimatedValue($item, $item->variant?->printing_time_minutes));
            $grams = $items->map(fn (OrderItem $item): ?int => $this->estimatedValue($item, $item->variant?->filament_weight_grams));
            $scheduled = Carbon::createFromFormat('!Y-m-d\TH:i', $data['scheduled_at'], (string) config('email.timezone'));
            if ($scheduled === null || $scheduled->format('Y-m-d\TH:i') !== $data['scheduled_at']) {
                throw ValidationException::withMessages(['scheduled_at' => 'Escolhe uma data e hora válidas em Lisboa.']);
            }

            $scheduled = $scheduled->setTimezone((string) config('app.timezone'));
            $estimatedMinutes = isset($data['estimated_minutes'])
                ? (int) $data['estimated_minutes']
                : ($minutes->containsStrict(null) ? null : $minutes->sum());

            // O perfil fica bloqueado até gravar, para dois pedidos não reservarem o mesmo horário.
            $overlaps = ProductionBatch::query()->where('printer_profile_id', $printer->id)
                ->whereNull('completed_at')
                ->where('scheduled_at', '<', $scheduled->copy()->addMinutes($estimatedMinutes ?? 1))
                ->get()
                ->contains(fn (ProductionBatch $planned): bool => $planned->scheduled_at->copy()
                    ->addMinutes($planned->estimated_minutes ?? 1)->gt($scheduled));
            if ($overlaps) {
                throw ValidationException::withMessages(['scheduled_at' => 'A impressora já tem um lote planeado para esse horário.']);
            }

            $estimatedGrams = $grams->containsStrict(null) ? null : $grams->sum();
            $spool = isset($data['spool_id'])
                ? $stock->assign((int) $data['spool_id'], $material?->id, $color?->id, $estimatedGrams)
                : null;
            $batch = ProductionBatch::query()->create([
                'printer_profile_id' => $printer->id,
                'filament_spool_id' => $spool?->id,
                'printer_name' => $printer->name,
                'material_name' => $material?->name,
                'color_name' => $color?->name,
                'machine_micros_per_hour' => $printer->hourlyCostMicros($pricing->electricityPriceMicrosPerKwh()),
                'material_cents_per_kg' => $material?->price_per_kg_cents,
                'scheduled_at' => $scheduled,
                'estimated_minutes' => $estimatedMinutes,
                'estimated_grams' => $estimatedGrams,
            ]);
            $batch->items()->attach($items->modelKeys());

            return $batch;
        });

        Log::info('Lote de produção planeado.', [
            'batch_id' => $batch->id, 'printer_id' => $batch->printer_profile_id, 'user_id' => $request->user()?->getKey(),
            'item_ids' => $data['item_ids'],
        ]);
        $this->toast('Lote planeado.');

        return back();
    }

    public function record(Request $request, ProductionBatch $batch, FilamentStock $stock): RedirectResponse
    {
        $data = $request->validate([
            'minutes' => ['required', 'integer', 'min:1', 'max:10080'],
            'grams' => [$batch->material_cents_per_kg === null ? 'nullable' : 'required', 'integer', 'min:0', 'max:100000'],
        ]);

        DB::transaction(function () use ($batch, $data, $stock): void {
            $current = ProductionBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $stock->consume($current, (int) ($data['grams'] ?? 0));
            $current->update([
                'actual_minutes' => $data['minutes'],
                'actual_grams' => $data['grams'] ?? null,
                'completed_at' => $current->completed_at ?? now(),
            ]);
        });

        Log::info('Medições de produção registadas.', [
            'batch_id' => $batch->id, 'user_id' => $request->user()?->getKey(),
            'minutes' => $data['minutes'], 'grams' => $data['grams'] ?? null,
        ]);
        $this->toast('Medições guardadas.');

        return back();
    }

    public function destroy(Request $request, ProductionBatch $batch): RedirectResponse
    {
        DB::transaction(function () use ($batch): void {
            $current = ProductionBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ($current->completed_at !== null) {
                throw ValidationException::withMessages(['batch' => 'Um lote com medições fica no histórico.']);
            }

            $current->delete();
        });

        Log::info('Planeamento de lote cancelado.', ['batch_id' => $batch->id, 'user_id' => $request->user()?->getKey()]);
        $this->toast('Lote cancelado. Os artigos voltaram à lista.');

        return back();
    }

    /** @return Builder<OrderItem> */
    private function availableItems(): Builder
    {
        $lastBatch = DB::table('production_batch_items')
            ->join('production_batches', 'production_batches.id', '=', 'production_batch_items.production_batch_id')
            ->whereColumn('production_batch_items.order_item_id', 'order_items.id')
            ->selectRaw('MAX(production_batches.completed_at)');

        return OrderItem::query()->whereIn('production_status', ['awaiting_production', 'printing', 'quality_check'])
            ->whereHas('order', fn ($query) => $query->where('status', 'in_production'))
            ->whereDoesntHave('productionBatches', fn ($query) => $query->whereNull('completed_at'))
            ->where(fn (Builder $queue) => $queue->whereDoesntHave('productionBatches')
                ->orWhereHas('statusHistories', fn ($history) => $history
                    // Depois de medir um lote, só um recuo de qualidade volta a pôr o artigo na lista.
                    ->whereIn('from_status', ['quality_check', 'ready'])
                    ->whereIn('to_status', ['awaiting_production', 'printing'])
                    ->where('created_at', '>', $lastBatch)));
    }

    private function materialKey(OrderItem $item): string
    {
        $material = $item->variant?->material_id;
        $color = $item->variant?->color_id;

        return $material === null || $color === null ? 'item-'.$item->id : "{$material}-{$color}";
    }

    private function estimatedValue(OrderItem $item, ?int $perUnit): ?int
    {
        return $perUnit !== null && $perUnit > 0 ? $perUnit * $item->qty : null;
    }

    /** @return array<string, mixed> */
    private function item(OrderItem $item): array
    {
        return [
            'id' => $item->id,
            'name' => $item->product_name,
            'qty' => $item->qty,
            'orderNumber' => $item->order->order_number,
            'promisedOn' => $item->order->promised_ship_on?->format('Y-m-d'),
            'estimatedMinutes' => $this->estimatedValue($item, $item->variant?->printing_time_minutes),
        ];
    }

    /** @return array<string, mixed> */
    private function batch(ProductionBatch $batch): array
    {
        // O custo (€/h da maquina e €/kg do filamento) e so para admins: o
        // papel Producao e "sem precos" (revisao de 2026-12).
        $costs = request()->user()?->isAdmin() === true;

        return [
            'id' => $batch->id,
            'printer' => $batch->printer_name,
            'spoolLabel' => $batch->filamentSpool?->label,
            'material' => $batch->material_name,
            'color' => $batch->color_name,
            'scheduledAt' => LisbonTime::format($batch->scheduled_at),
            'completedAt' => LisbonTime::format($batch->completed_at),
            'items' => $batch->items->map(fn (OrderItem $item): array => $this->item($item))->values()->all(),
            'estimatedMinutes' => $batch->estimated_minutes,
            'estimatedGrams' => $batch->estimated_grams,
            'estimatedCostCents' => $costs ? $batch->costCents($batch->estimated_minutes, $batch->estimated_grams) : null,
            'actualMinutes' => $batch->actual_minutes,
            'actualGrams' => $batch->actual_grams,
            'actualCostCents' => $costs ? $batch->costCents($batch->actual_minutes, $batch->actual_grams) : null,
        ];
    }
}
