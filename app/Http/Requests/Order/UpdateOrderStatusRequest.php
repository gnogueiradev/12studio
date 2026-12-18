<?php

namespace App\Http\Requests\Order;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOrderStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * `force` e a confirmacao explicita de que o admin quer avancar com o
     * pagamento por regularizar; o OrderService exige a nota que a acompanha.
     *
     * O seguimento so conta ao marcar "Enviada" (o controller ignora-o nos
     * outros estados); as regras sao as do formulario de detalhes, com o link
     * so em http/https porque vai para o href e para o botao do email.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(Order::STATUSES)],
            'note' => ['nullable', 'string', 'max:300'],
            'force' => ['boolean'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'tracking_url' => ['nullable', 'url:http,https', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'tracking_number' => 'número de seguimento',
            'tracking_url' => 'link de seguimento',
        ];
    }
}
