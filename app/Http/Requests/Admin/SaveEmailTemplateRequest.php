<?php

namespace App\Http\Requests\Admin;

use App\Email\Templates\TemplateCatalog;
use App\Http\Requests\AdminFormRequest;

/**
 * Gravar, repor ou restaurar um template do catalogo: todos levam a `version`
 * que se leu (0 se nada estava gravado).
 *
 * O texto dos campos valida-se no `EmailTemplates` (o limite, as variaveis do
 * template, as chavetas), com o erro no campo; aqui so a versao.
 */
class SaveEmailTemplateRequest extends AdminFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'version.*' => 'Falta a versão do template. Recarrega a página.',
        ];
    }

    /**
     * Os campos do template que vieram no pedido. Um campo que nao veio fica
     * como estava.
     *
     * @return array<string, mixed>
     */
    public function fields(string $key): array
    {
        return $this->only(TemplateCatalog::get($key)->fieldNames());
    }

    public function expectedVersion(): int
    {
        return $this->integer('version');
    }
}
