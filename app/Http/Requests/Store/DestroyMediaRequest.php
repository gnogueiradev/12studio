<?php

namespace App\Http\Requests\Store;

use App\Http\Requests\AdminFormRequest;

/**
 * Apagar varias imagens da biblioteca de uma vez (a selecao da galeria de
 * media). So imagens da biblioteca: as fotografias de produto apagam-se na
 * pagina do produto.
 */
class DestroyMediaRequest extends AdminFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['ids' => 'imagens', 'ids.*' => 'imagem'];
    }
}
