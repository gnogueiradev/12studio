<?php

namespace App\Mcp\Tools\Read;

use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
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

#[Name('template_preview')]
#[Title('Pré-visualizar um template de email')]
#[Description('O assunto e o texto simples com que o email sai agora (com o que está gravado), sempre com dados de exemplo e nunca de uma pessoa real. Sem HTML. Usa-o antes e depois de template_save: antes, para o dono ver o que está; depois, para confirmar o que ficou. O texto proposto (por gravar) vem na resposta do primeiro passo de template_save. A "variant" só existe em order_confirmation ("multibanco").')]
#[IsReadOnly]
#[IsIdempotent]
class TemplatePreviewTool extends StudioTool
{
    public function __construct(
        private TemplatePreview $previews,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->required()->description('A chave do template (de templates_list).'),
            'variant' => $schema->string()->description('Variante do email (ex. "multibanco" em order_confirmation).'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(array_keys(TemplateCatalog::all()))],
            'variant' => ['nullable', 'string'],
        ], ['key.in' => 'Template desconhecido. Usa templates_list para ver as chaves.']);

        $variant = $data['variant'] ?? null;
        $variant = is_string($variant) && $variant !== '' ? $variant : TemplatePreview::VARIANT_DEFAULT;

        if (! array_key_exists($variant, TemplatePreview::variants($data['key']))) {
            return Response::error('Variante desconhecida. As deste template: '.implode(', ', array_keys(TemplatePreview::variants($data['key']))).'.');
        }

        // Nunca uma pessoa real: sem email, so os dados de exemplo.
        ['mail' => $mail, 'sample' => $sample] = $this->previews->build($data['key'], null, $variant);

        return Response::structured([
            'key' => $data['key'],
            'variant' => $variant,
            'sample' => $sample,
            'subject' => (string) $mail->envelope()->subject,
            'text' => $mail->textPart(),
        ]);
    }
}
