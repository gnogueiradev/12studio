<?php

namespace App\Services;

use App\Models\FilamentSpool;
use App\Models\ProductionBatch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class FilamentStock
{
    /** @return Collection<int, FilamentSpool> */
    public function spools(): Collection
    {
        return FilamentSpool::query()->with(['material', 'color'])->orderBy('label')->get();
    }

    /** @return array<string, mixed> */
    public function row(FilamentSpool $spool, int $reserved): array
    {
        return [
            'id' => $spool->id,
            'label' => $spool->label,
            'group' => "{$spool->material_id}-{$spool->color_id}",
            'material' => $spool->material->name,
            'color' => $spool->color->name,
            'initialGrams' => $spool->initial_grams,
            'remainingGrams' => $spool->remaining_grams,
            'reservedGrams' => $reserved,
            'availableGrams' => $spool->remaining_grams - $reserved,
        ];
    }

    /** @return array<int, int> */
    public function reservations(): array
    {
        return ProductionBatch::query()->whereNotNull('filament_spool_id')->whereNull('completed_at')
            ->groupBy('filament_spool_id')->selectRaw('filament_spool_id, SUM(estimated_grams) AS reserved')
            ->toBase()->pluck('reserved', 'filament_spool_id')->map(fn ($grams): int => (int) $grams)->all();
    }

    public function assign(int $id, ?int $materialId, ?int $colorId, ?int $grams): FilamentSpool
    {
        $spool = FilamentSpool::query()->lockForUpdate()->find($id);
        if ($spool === null || $spool->material_id !== $materialId || $spool->color_id !== $colorId) {
            throw ValidationException::withMessages(['spool_id' => 'Seleciona uma bobine com o mesmo material e cor.']);
        }

        $planned = $spool->batches()->whereNull('completed_at')->sum('estimated_grams');
        if ($spool->remaining_grams <= 0 || ($grams ?? 0) > $spool->remaining_grams - $planned) {
            throw ValidationException::withMessages(['spool_id' => 'A bobine não tem filamento disponível suficiente para este lote.']);
        }

        return $spool;
    }

    public function consume(ProductionBatch $batch, int $grams): void
    {
        if ($batch->filament_spool_id === null) {
            return;
        }

        $spool = FilamentSpool::query()->lockForUpdate()->findOrFail($batch->filament_spool_id);
        // Editar uma medição desconta só a diferença. Repetir a mesma gravação não mexe no saldo.
        $remaining = $spool->remaining_grams - ($grams - ($batch->actual_grams ?? 0));
        if ($remaining < 0) {
            throw ValidationException::withMessages(['grams' => 'O consumo excede a quantidade disponível na bobine.']);
        }

        $spool->update(['remaining_grams' => $remaining]);
    }
}
