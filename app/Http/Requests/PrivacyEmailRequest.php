<?php

namespace App\Http\Requests;

/**
 * O email de um pedido RGPD (exportar ou apagar), sempre no corpo do pedido:
 * nunca no URL, que fica nos logs e no historico do browser.
 */
class PrivacyEmailRequest extends AdminFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }
}
