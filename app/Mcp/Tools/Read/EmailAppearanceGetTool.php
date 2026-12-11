<?php

namespace App\Mcp\Tools\Read;

use App\Mcp\Tools\StudioTool;
use App\Models\User;
use App\Services\EmailAppearance;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('email_appearance_get')]
#[Title('Ver o aspeto dos emails')]
#[Description('O aspeto de todos os emails que a loja manda (cores, letra, cantos, topo e a linha extra do rodapé): os valores atuais ("values"), os de origem ("defaults"), se foi mudado ("custom"), as opções de cada campo ("options": as cores com o que pintam, as letras, os cantos e o topo, que são listas fechadas) e a versão, que email_appearance_save pede de volta. As cores são sempre #rrggbb. O texto de cada email não é daqui: é dos templates (template_get, template_save).')]
#[IsReadOnly]
#[IsIdempotent]
class EmailAppearanceGetTool extends StudioTool
{
    public function __construct(
        private EmailAppearance $appearance,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $change = $this->appearance->lastChange();

        return Response::structured([
            'version' => $this->appearance->version(),
            'custom' => $this->appearance->isCustom(),
            'values' => $this->appearance->values(),
            'defaults' => EmailAppearance::defaults(),
            'options' => EmailAppearance::options(),
            'changed_at' => $change['at'],
            'changed_by' => $change['by'],
        ]);
    }
}
