<?php

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * O Fortify baixa o email no login e o SQLite compara com maiusculas:
     * "Ana@" gravado no perfil trancava a pessoa fora da conta.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = $this->profileRules($this->user()->id);

        // Na equipa, so o dono muda emails: o seu aqui, os dos outros em
        // /admin/utilizadores (revisao de seguranca de 2026-12-10). O email e
        // o destino do link de reposicao de password, e uma sessao roubada
        // de um admin mudava-o sem o dono dar por nada.
        if (! self::canChangeEmail($this->user())) {
            // O email gravado tal como esta e tambem em minusculas (o
            // prepareForValidation baixa o que vem): uma conta antiga com
            // maiusculas continua a poder mudar o nome.
            $current = (string) $this->user()->email;
            $rules['email'][] = Rule::in([$current, mb_strtolower($current)]);
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.in' => 'O teu email só pode ser mudado pelo dono, em Utilizadores.',
        ];
    }

    public static function canChangeEmail(User $user): bool
    {
        return ! $user->isStaff() || $user->isOwner();
    }
}
