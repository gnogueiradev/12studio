<?php

namespace App\Mcp\Tools\Read;

use App\Email\Templates\TemplateCatalog;
use App\Mcp\Tools\StudioTool;
use App\Models\EmailTemplate;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('templates_list')]
#[Title('Listar templates de email')]
#[Description('Os emails que a loja envia e o dono pode editar (chave, nome, família, se já tem texto gravado e a versão), mais os modelos de newsletter (id e nome). Para ver os campos e as variáveis de um, usa template_get.')]
#[IsReadOnly]
#[IsIdempotent]
class TemplatesListTool extends StudioTool
{
    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $stored = EmailTemplate::query()
            ->where('type', EmailTemplate::TYPE_LAYERED)
            ->get()
            ->keyBy('key');

        $templates = [];

        foreach (TemplateCatalog::all() as $definition) {
            $row = $stored->get($definition->key);
            $content = $row->content ?? [];

            $templates[] = [
                'key' => $definition->key,
                'label' => $definition->label,
                'family' => $definition->family,
                // Gravado e depois reposto (sem campos gravados) e o original.
                'saved' => array_intersect_key($content, array_flip($definition->fieldNames())) !== [],
                'version' => $row->version ?? 0,
            ];
        }

        $models = EmailTemplate::query()
            ->where('type', EmailTemplate::TYPE_BLOCKS)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (EmailTemplate $model): array => ['id' => $model->id, 'name' => (string) $model->name])
            ->all();

        return Response::structured([
            'templates' => $templates,
            'models' => $models,
        ]);
    }
}
