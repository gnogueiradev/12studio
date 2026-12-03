<?php

namespace App\Mcp\Tools\Read;

use App\Email\Locale\MailLocale;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplateLayouts;
use App\Mcp\Tools\StudioTool;
use App\Models\User;
use App\Newsletter\NewsletterSections;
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
#[Description('Os campos de um template (valor atual, valor por omissão do catálogo e se está gravado), as variáveis que o texto aceita ({{nome}} ou {{nome|recurso}}, com rótulo e exemplo) e a versão, que template_save pede de volta. Cada língua tem o seu texto e a sua versão: "locale" (pt por omissão) escolhe a língua. "layout_supported" diz se o template aceita um layout (só as automações). Se aceita, vêm também: "layout" (o gravado nessa língua, ou null: o email sai como hoje), "default_layout" (o de hoje, por blocos: o ponto de partida para um novo), "blocks" (os blocos dinâmicos deste template, que a loja preenche ao enviar, com os obrigatórios marcados), "sections" (os tipos de secção que aceita) e "section_shapes" (a forma de cada secção). Para mudar o layout, template_save.')]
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
            'locale' => $schema->string()->description('A língua do texto (pt por omissão; as que a loja tem ligadas, ex. en).'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(array_keys(TemplateCatalog::all()))],
            'locale' => ['nullable', 'string', Rule::in(MailLocale::offered())],
        ], [
            'key.in' => 'Template desconhecido. Usa templates_list para ver as chaves.',
            'locale.in' => 'Língua desconhecida ou desligada na loja. As disponíveis: '.implode(', ', MailLocale::offered()).'.',
        ]);

        $locale = $data['locale'] ?? (string) config('locales.default');
        $definition = TemplateCatalog::get($data['key']);
        $state = $this->templates->state($definition->key, $locale);

        $supported = TemplateLayouts::supports($definition->key);

        return Response::structured([
            'key' => $definition->key,
            'label' => $definition->label,
            'family' => $definition->family,
            'locale' => $locale,
            'version' => $state['version'],
            'fields' => array_map(fn (array $field): array => [
                'name' => $field['name'],
                'label' => $field['label'],
                'kind' => $field['kind'],
                'value' => $state['fields'][$field['name']],
                'default' => TemplateCatalog::defaultText($definition, $field['name'], $locale),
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
            'layout_supported' => $supported,
            ...($supported ? [
                'layout' => $state['layout'],
                'default_layout' => TemplateLayouts::default($definition->key),
                'blocks' => TemplateLayouts::blocks($definition->key),
                'sections' => TemplateLayouts::sections($definition->key),
                'section_shapes' => NewsletterSections::SECTION_SHAPES,
            ] : []),
        ]);
    }
}
