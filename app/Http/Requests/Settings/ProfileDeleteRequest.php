<?php

namespace App\Http\Requests\Settings;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProfileDeleteRequest extends FormRequest
{
    use PasswordValidationRules;

    /**
     * A equipa (dono incluido) nao se apaga a si propria (revisao de
     * seguranca de 2026-12-10): apagar levava os rascunhos de encomenda e a
     * autoria no historico, e uma sessao roubada bastava para o fazer. Contas
     * da equipa desativam-se, pelo dono, em /admin/utilizadores.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && ! $user->isStaff();
    }

    protected function failedAuthorization(): void
    {
        throw new AuthorizationException('As contas da equipa não se apagam: o dono desativa-as em Utilizadores.');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'password' => $this->currentPasswordRules(),
        ];
    }
}
