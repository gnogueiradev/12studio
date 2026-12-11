<?php

namespace App\Http\Requests\Shop;

use App\Http\Requests\Concerns\DetectsBotSubmissions;
use App\Shop\Countries;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * O pedido de envio para fora de Portugal, no /finalizar: quem mora noutro
 * pais deixa a morada e a loja ve se consegue enviar e por quanto. Abre uma
 * conversa com o carrinho (o servidor le-o do cookie, nao daqui); a resposta
 * e um orcamento com os portes.
 *
 * O anti-spam e o dos formularios da montra (DetectsBotSubmissions): o spam
 * recebe um sucesso falso e nao fica nada gravado.
 */
class RequestShippingAbroadRequest extends FormRequest
{
    use DetectsBotSubmissions;

    private ?bool $spam = null;

    public function authorize(): bool
    {
        return true;
    }

    public function isSpam(): bool
    {
        return $this->spam ??= $this->looksLikeABot();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        if ($this->isSpam()) {
            return [];
        }

        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'regex:/@[^@\s]+\.[A-Za-z]{2,}$/'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9\s\-()]{6,}$/'],
            'country' => ['required', 'string', Rule::in(Countries::CODES)],
            'line1' => ['required', 'string', 'max:120'],
            'line2' => ['nullable', 'string', 'max:120'],
            // Ha paises sem codigo postal; os que o tem usam formas muito diferentes.
            'postal_code' => ['nullable', 'string', 'max:20'],
            'city' => ['required', 'string', 'max:80'],
            'message' => ['nullable', 'string', 'max:2000'],
            'started' => ['required', 'string'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        if ($this->isSpam()) {
            return [];
        }

        return [function (Validator $validator): void {
            if ($this->startedTooLongAgo()) {
                $validator->errors()->add('started', trans('store.conversation.expired'));
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.regex' => trans('validation.email'),
            'phone.regex' => trans('store.checkout.errors.phone'),
            'country.required' => trans('store.checkout.abroad.country_required'),
            'country.in' => trans('store.checkout.abroad.country_required'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => trans('store.attributes.name'),
            'email' => trans('store.attributes.email'),
            'phone' => trans('store.attributes.mobile'),
            'line1' => trans('store.attributes.address'),
            'line2' => trans('store.attributes.address_more'),
            'postal_code' => trans('store.attributes.postal_code'),
            'city' => trans('store.attributes.city'),
            'message' => trans('store.attributes.message'),
        ];
    }

    /**
     * @return array{name: string, email: string, phone: string}
     */
    public function customer(): array
    {
        return [
            'name' => (string) $this->validated('name'),
            'email' => (string) $this->validated('email'),
            'phone' => (string) $this->validated('phone'),
        ];
    }

    /**
     * @return array{line1: string, line2: string|null, postal_code: string|null, city: string}
     */
    public function address(): array
    {
        return [
            'line1' => (string) $this->validated('line1'),
            'line2' => $this->filled('line2') ? (string) $this->validated('line2') : null,
            'postal_code' => $this->filled('postal_code') ? (string) $this->validated('postal_code') : null,
            'city' => (string) $this->validated('city'),
        ];
    }
}
