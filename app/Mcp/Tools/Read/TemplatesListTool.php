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
#[Description('Os emails que a loja envia e o dono pode editar (chave, nome, família, se já tem texto gravado em português e a versão do português, em que línguas há texto gravado, se tem layout próprio em português ("has_layout") e em que línguas o tem ("layout_locales")), mais os modelos de newsletter (id e nome). Para ver os campos e as variáveis de um, usa template_get.')]
#[IsReadOnly]
#[IsIdempotent]
class TemplatesListTool extends StudioTool
{
    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        // Uma linha por `(key, locale)`: `saved` e `version` sao os do
        // portugues (como sempre); as outras linguas vao em `saved_locales`.
        $stored = EmailTemplate::query()
            ->where('type', EmailTemplate::TYPE_LAYERED)
            ->orderBy('id')
            ->get()
            ->groupBy('key');
        $order = array_keys((array) config('locales.available'));
        $default = (string) config('locales.default');

        $templates = [];

        foreach (TemplateCatalog::all() as $definition) {
            $rows = $stored->get($definition->key, collect());
            $row = $rows->firstWhere('locale', $default);
            $content = $row->content ?? [];
            $names = array_flip($definition->fieldNames());
            $savedLocales = $rows
                ->filter(fn (EmailTemplate $each): bool => array_intersect_key($each->content ?? [], $names) !== [])
                ->sortBy(fn (EmailTemplate $each): int => (int) array_search($each->locale, $order, true))
                ->pluck('locale')
                ->values()
                ->all();

            $templates[] = [
                'key' => $definition->key,
                'label' => $definition->label,
                'family' => $definition->family,
                // Gravado e depois reposto (sem campos gravados) e o original.
                'saved' => array_intersect_key($content, array_flip($definition->fieldNames())) !== [],
                'version' => $row->version ?? 0,
                // As linguas com texto gravado (a lista inclui o portugues).
                'saved_locales' => $savedLocales,
                // O layout proprio: o do portugues e as linguas que o tem.
                'has_layout' => is_array($content['layout'] ?? null),
                'layout_locales' => $rows
                    ->filter(fn (EmailTemplate $each): bool => is_array($each->content['layout'] ?? null))
                    ->sortBy(fn (EmailTemplate $each): int => (int) array_search($each->locale, $order, true))
                    ->pluck('locale')
                    ->values()
                    ->all(),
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
