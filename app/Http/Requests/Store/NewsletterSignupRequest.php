<?php

namespace App\Http\Requests\Store;

use App\Http\Requests\Conversation\OpenConversationRequest;
use App\Models\PromoCode;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Crypt;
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

        $started = $this->startedAt();
        $elapsed = $started === null ? null : now()->getTimestamp() - $started;

        return $this->spam = trim((string) $this->input('website', '')) !== ''
            || $elapsed === null
            || $elapsed < OpenConversationRequest::MIN_SECONDS;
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
            $started = $this->startedAt();

            if ($started !== null && now()->getTimestamp() - $started > OpenConversationRequest::MAX_SECONDS) {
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

    private function startedAt(): ?int
    {
        try {
            $value = Crypt::decryptString((string) $this->input('started', ''));
        } catch (DecryptException) {
            return null;
        }

        return ctype_digit($value) ? (int) $value : null;
    }
}
