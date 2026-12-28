<?php

namespace App\Http\Requests\Shop;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Corrigir a personalizacao de uma linha do carrinho. Aqui so a forma: o que
 * cada campo aceita e do CartService, com as mesmas regras do "Adicionar".
 */
class UpdateCartItemPersonalizationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'personalization' => ['present', 'nullable', 'array', 'max:20'],
            'personalization.*' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_scalar($value)) {
                    $fail(trans('validation.string', ['attribute' => $attribute]));
                }
            }],
        ];
    }
}
