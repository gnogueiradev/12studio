<?php

namespace App\Http\Requests\Shop;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * O brinde que o cliente escolheu no carrinho. Se a variante cabe no escalao
 * atingido e se a personalizacao serve e do CartService.
 */
class ChooseGiftRequest extends FormRequest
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
            'variant_id' => ['required', 'integer', 'min:1'],
            // O email do checkout: um codigo pessoal so vale com ele, e muda o escalao.
            'email' => ['nullable', 'string', 'email:rfc', 'max:255'],
            'personalization' => ['nullable', 'array', 'max:20'],
            // So valores simples, como ao adicionar ao carrinho.
            'personalization.*' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_scalar($value)) {
                    $fail(trans('validation.string', ['attribute' => $attribute]));
                }
            }],
        ];
    }
}
