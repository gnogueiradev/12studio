<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FilamentSpool;
use App\Models\Material;
use App\Services\FilamentStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class FilamentSpoolController extends Controller
{
    public function index(FilamentStock $stock): Response
    {
        $reserved = $stock->reservations();

        return Inertia::render('admin/materiais/bobines', [
            'materials' => Material::query()->where('active', true)->with('colors')->orderBy('name')->get()
                ->map(fn (Material $material): array => [
                    'id' => $material->id,
                    'name' => $material->name,
                    'colors' => $material->colors->map(fn ($color): array => ['id' => $color->id, 'name' => $color->name])->values()->all(),
                ]),
            'spools' => $stock->spools()->map(fn (FilamentSpool $spool): array => $stock->row($spool, $reserved[$spool->id] ?? 0)),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'material_id' => ['required', 'integer'],
            'color_id' => ['required', 'integer'],
            'label' => ['required', 'string', 'max:80'],
            'grams' => ['required', 'integer', 'min:1', 'max:30000'],
        ]);
        $material = Material::query()->where('active', true)->find((int) $data['material_id']);
        if ($material === null || ! $material->colors()->whereKey((int) $data['color_id'])->exists()) {
            throw ValidationException::withMessages(['color_id' => 'Seleciona uma cor disponível neste material.']);
        }

        $spool = FilamentSpool::query()->create([
            'material_id' => $material->id, 'color_id' => $data['color_id'], 'label' => $data['label'],
            'initial_grams' => $data['grams'], 'remaining_grams' => $data['grams'],
        ]);

        Log::info('Bobine de filamento registada.', ['spool_id' => $spool->id, 'material_id' => $spool->material_id, 'user_id' => $request->user()?->getKey()]);
        $this->toast('Bobine registada.');

        return back();
    }
}
