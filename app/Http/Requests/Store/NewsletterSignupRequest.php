<?php

namespace App\Http\Requests\Store;

use App\Http\Requests\Concerns\DetectsBotSubmissions;
use App\Models\PromoCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A inscricao na newsletter, no rodape da montra. Rota publica: o travao e o
 * throttle da rota e o anti-spam, como nas conversas (OpenConversationRequest):
 * `website` e um campo escondido que so um robo preenche, e `started` e a hora
 * a que a pagina abriu, encriptada pelo servidor (um envio em menos de 3
 * segundos e de um robo). O spam recebe o mesmo sucesso, sem gravar nada.
 */
class NewsletterSignupRequest extends FormRequest
{
    use DetectsBotSubmissions;

    private ?bool $spam = null;

    public function authorize(): bool
    {
        return true;
    }

    public function isSpam(): bool
    {
        if ($this->spam !== null) {
            return $this->spam;
        }

        return $this->spam = $this->looksLikeABot();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        // Spam: nada a validar, o controlador responde com o sucesso falso.
        if ($this->isSpam()) {
            return [];
        }

        return [
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'consent' => ['accepted'],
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
    public function attributes(): array
    {
        return [
            'email' => trans('store.attributes.email'),
            'consent' => trans('store.attributes.consent_short'),
        ];
    }

    /** O email normalizado (minusculas, sem espacos), ou null se nao der. */
    public function email(): ?string
    {
        return PromoCode::normalizeEmail((string) $this->validated('email'));
    }
}
