<?php

namespace App\Http\Requests\Shop;

use Illuminate\Foundation\Http\FormRequest;

/**
 * O 1.o passo do /finalizar: o email e a caixa do lembrete do carrinho. Com
 * sessao de cliente o email do pedido e ignorado (manda o da conta), mas a
 * regra e a mesma do "Pagar".
 */
class SaveCheckoutEmailRequest extends FormRequest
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
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'regex:/@[^@\s]+\.[A-Za-z]{2,}$/'],
            'reminder' => ['boolean'],
        ];
    }
}
