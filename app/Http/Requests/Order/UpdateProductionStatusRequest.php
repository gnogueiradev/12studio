<?php

namespace App\Http\Requests\Order;

use App\Models\OrderItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductionStatusRequest extends FormRequest
{
    /**
     * Admins em qualquer artigo; a equipa de produção só nos de encomendas que
     * estão no quadro, a mesma regra dos ficheiros aprovados. Antes mudava o
     * estado de qualquer artigo pelo id, e numa encomenda paga ainda fora do
     * quadro isso mandava ao cliente o email "em produção" (revisão de
     * segurança de 2026-12-10).
     */
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null || ! $user->canAccessProduction()) {
            return false;
        }

        $item = $this->route('item');

        return $user->isAdmin() || ($item instanceof OrderItem && OrderItem::query()->onProductionBoard()->whereKey($item->id)->exists());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'production_status' => ['required', Rule::in(OrderItem::PRODUCTION_STATUSES)],
            'note' => ['nullable', 'string', 'max:300'],
        ];
    }
}
