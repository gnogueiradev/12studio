<?php

namespace App\Mcp\Tools\Read;

use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateCatalog;
use App\Mcp\Tools\StudioTool;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('template_get')]
#[Title('Ver um template de email')]
#[Description('Os campos de um template (valor atual, valor por omissão do catálogo e se está gravado), as variáveis que o texto aceita ({{nome}} ou {{nome|recurso}}, com rótulo e exemplo) e a versão, que template_save pede de volta.')]
#[IsReadOnly]
#[IsIdempotent]
class TemplateGetTool extends StudioTool
{
    public function __construct(
        private EmailTemplates $templates,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->required()->description('A chave do template (de templates_list).'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(array_keys(TemplateCatalog::all()))],
        ], ['key.in' => 'Template desconhecido. Usa templates_list para ver as chaves.']);

        $definition = TemplateCatalog::get($data['key']);
        $state = $this->templates->state($definition->key);

        return Response::structured([
            'key' => $definition->key,
            'label' => $definition->label,
            'family' => $definition->family,
            'version' => $state['version'],
            'fields' => array_map(fn (array $field): array => [
                'name' => $field['name'],
                'label' => $field['label'],
                'kind' => $field['kind'],
                'value' => $state['fields'][$field['name']],
                'default' => $definition->defaults[$field['name']] ?? '',
                'saved' => $state['saved'][$field['name']],
            ], $definition->fields),
            'variables' => array_map(
                fn (string $name, array $variable): array => [
                    'name' => $name,
                    'label' => $variable['label'],
                    'example' => $variable['example'],
                ],
                array_keys($definition->variables),
                array_values($definition->variables),
            ),
        ]);
    }
}
