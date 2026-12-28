<?php

namespace App\Http\Requests\Conversation;

use App\Http\Requests\Concerns\DetectsBotSubmissions;
use App\Services\StoreSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A declaracao de livre resolucao (/livre-resolucao): quem compra diz que
 * desiste, sem ter de explicar porque. So se pede o que a lei deixa pedir: o
 * nome, o que identifica a compra e o email para onde vai a confirmacao.
 *
 * Usa os sinais de robo dos outros formularios, mas nunca responde com um
 * sucesso falso: quem ficasse a pensar que a declaracao seguiu podia deixar
 * passar os 14 dias.
 */
class WithdrawalRequest extends FormRequest
{
    use DetectsBotSubmissions;

    /** O email de confirmacao repete estes textos: um link aqui servia para mandar spam a terceiros. */
    private const NO_LINKS = 'not_regex:~https?:|www\.|//~i';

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
            'name' => ['required', 'string', 'max:120', self::NO_LINKS],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'regex:/@[^@\s]+\.[A-Za-z]{2,}$/'],
            'order_number' => ['required', 'string', 'max:40', self::NO_LINKS],
            'items' => ['nullable', 'string', 'max:500', self::NO_LINKS],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->looksLikeABot()) {
                $validator->errors()->add('started', trans('store.withdrawal.not_sent', [
                    'email' => app(StoreSettings::class)->toForm()['contact_email'],
                ]));
            } elseif ($this->startedTooLongAgo()) {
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
            'not_regex' => trans('store.withdrawal.no_links'),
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
            'order_number' => trans('store.attributes.order_number'),
            'items' => trans('store.attributes.withdrawal_items'),
        ];
    }

    /**
     * O que a pessoa declarou, tal como vai para a conversa e para o email.
     *
     * @return array{name: string, email: string, order_number: string, items: string}
     */
    public function declaration(): array
    {
        $items = trim((string) $this->validated('items'));

        return [
            'name' => trim((string) $this->validated('name')),
            'email' => trim((string) $this->validated('email')),
            'order_number' => trim((string) $this->validated('order_number')),
            'items' => $items !== '' ? $items : trans('store.withdrawal.whole_order'),
        ];
    }
}
