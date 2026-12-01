<?php

namespace App\Mcp\Tools\Write;

use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Email\Templates\TemplateCatalog;
use App\Mcp\Tools\WriteTool;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('template_save')]
#[Title('Gravar um template de email')]
#[Description('Muda o texto dos emails que os clientes recebem, a partir do próximo envio. "fields" tem só os campos a mudar (nomes de template_get); os outros ficam como estavam. "version" é a que template_get devolveu (0 se nada estava gravado): se entretanto alguém gravou, recusa e nada muda. Valida como o backoffice (limites, variáveis do template, **negrito**). Devolve a versão nova. Mostra antes o template_preview ao dono.')]
#[IsDestructive(false)]
class TemplateSaveTool extends WriteTool
{
    public function __construct(
        private EmailTemplates $templates,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->required()->description('A chave do template (de templates_list).'),
            'fields' => $schema->object()->required()->description('Os campos a gravar, nome => texto. Um campo de texto pode ficar vazio; o assunto não.'),
            'version' => $schema->integer()->min(0)->required()->description('A versão lida em template_get.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(array_keys(TemplateCatalog::all()))],
            'fields' => ['required', 'array'],
            'version' => ['required', 'integer', 'min:0'],
        ], ['key.in' => 'Template desconhecido. Usa templates_list para ver as chaves.']);

        $definition = TemplateCatalog::get($data['key']);
        $unknown = array_diff(array_keys($data['fields']), $definition->fieldNames());

        if ($unknown !== []) {
            return Response::error('Campos que este template não tem: '.implode(', ', $unknown).'. Os campos são: '.implode(', ', $definition->fieldNames()).'.');
        }

        $before = $this->templates->state($definition->key);

        try {
            $saved = $this->templates->saveLayered($definition->key, $data['fields'], (int) $data['version'], $user);
        } catch (StaleTemplateException $e) {
            return Response::error($e->getMessage());
        } catch (ValidationException $e) {
            return Response::error('Dados inválidos: '.collect($e->errors())->flatten()->implode(' '));
        }

        $this->changes = [
            'key' => $definition->key,
            'before' => array_intersect_key($before['fields'], $data['fields']),
            'after' => array_intersect_key($this->templates->state($definition->key)['fields'], $data['fields']),
        ];

        return Response::structured([
            'message' => 'Template gravado. Vale a partir do próximo email.',
            'key' => $definition->key,
            'version' => $saved->version,
        ]);
    }
}
