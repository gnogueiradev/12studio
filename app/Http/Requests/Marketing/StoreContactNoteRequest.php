<?php

namespace App\Http\Requests\Marketing;

use App\Http\Requests\AdminFormRequest;

/**
 * Uma nota da equipa sobre um contacto. O email vem da chave da rota, nunca do
 * corpo do pedido.
 */
class StoreContactNoteRequest extends AdminFormRequest
{
    public const MAX_BODY = 2000;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:'.self::MAX_BODY],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['body' => 'nota'];
    }
}
