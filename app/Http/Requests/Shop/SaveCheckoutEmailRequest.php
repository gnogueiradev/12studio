<?php

namespace App\Http\Requests\Shop;

use Illuminate\Foundation\Http\FormRequest;

/**
 * O 1.o passo do /finalizar: o email e a caixa de novidades, ofertas e
 * lembretes (`reminder`). Com sessao de cliente o email do pedido e ignorado
 * (manda o da conta), mas a regra e a mesma do "Pagar".
 *
 * Uma pagina aberta antes de a rota (b) sair ainda manda `reminder_mode`: o
 * campo a mais e ignorado (nao tem regra, por isso nao entra em `validated`),
 * para um erro num campo que nao se ve nunca bloquear a venda.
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
