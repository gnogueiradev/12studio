<?php

namespace App\Http\Requests\Setting;

use App\Http\Requests\AdminFormRequest;

class UpdateBrandSettingsRequest extends AdminFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // Curto de proposito: vai no cabecalho da montra, no <title> de
            // cada pagina e no assunto dos emails.
            // Sem < > nem caracteres de controlo: o nome ia cru para o
            // <title> das paginas (agora escapado no app.tsx; isto e a
            // segunda tranca). O & fica: "Twelve & Co" e um nome valido.
            'name' => ['required', 'string', 'max:40', 'regex:/\A[^<>\x00-\x1F\x7F]*\z/u'],
            'tagline' => ['nullable', 'string', 'max:120', 'regex:/\A[^<>\x00-\x1F\x7F]*\z/u'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nome da loja',
            'tagline' => 'frase do rodapé',
        ];
    }
}
