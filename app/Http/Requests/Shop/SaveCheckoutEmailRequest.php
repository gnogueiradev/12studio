<?php

namespace App\Http\Requests\Shop;

use App\Shop\ReminderOffer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * O 1.o passo do /finalizar: o email e a caixa do lembrete do carrinho. Com
 * sessao de cliente o email do pedido e ignorado (manda o da conta), mas a
 * regra e a mesma do "Pagar".
 *
 * `reminder_mode` e a caixa que a pagina mostrou (R15): vai sempre que a
 * caixa esta a mostra e e obrigatorio com ela marcada (marcar so quer dizer
 * alguma coisa com o modo). Nao se exige pela oferta de agora do servidor:
 * uma pagina aberta antes de o dono ligar a automacao nao a mostrou, e um
 * erro num campo que nao se ve bloqueava a venda.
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
            'reminder_mode' => ['nullable', 'string', 'required_if_accepted:reminder', Rule::in(ReminderOffer::MODES)],
        ];
    }
}
