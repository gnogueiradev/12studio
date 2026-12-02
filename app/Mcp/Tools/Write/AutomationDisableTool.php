<?php

namespace App\Mcp\Tools\Write;

use App\Automations\Automations;
use App\Mcp\Tools\WriteTool;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

/**
 * Desliga uma automacao num so passo: parar de mandar emails nunca faz mal
 * a ninguem. Os que ja estao na fila nao saem (o envio volta a perguntar se
 * a automacao esta ligada). Como no backoffice, fica registado quem desligou.
 */
#[Name('automation_disable')]
#[Title('Desligar uma automação de email')]
#[Description('Desliga uma automação: a loja deixa de mandar esses emails, e os que estavam à espera já não saem. Faz-se numa só chamada; numa automação já desligada nada muda. Para voltar a ligar usa automation_enable.')]
#[IsDestructive(false)]
#[IsIdempotent]
class AutomationDisableTool extends WriteTool
{
    /** A nota de uma automacao com interruptor proprio (as ofertas). */
    public const EXTERNAL_NOTE = 'Esta automação usa o interruptor das ofertas nas definições da montra: desligá-la aqui desligou-o lá também.';

    public function __construct(private Automations $automations) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->required()->description('A chave da automação (de automations_list).'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(array_keys($this->automations->all()))],
        ], ['key.in' => 'Automação desconhecida. Usa automations_list para ver as chaves.']);

        $automation = $this->automations->get($data['key']);
        $key = $automation->key();

        if (! $this->automations->enabled($key)) {
            return Response::structured([
                'message' => "{$automation->label()}: já está desligada. Nada mudou.",
                'key' => $key,
                'enabled' => false,
            ]);
        }

        $external = $automation->externalEnabled() !== null;

        $this->automations->disable($key, $user);

        $this->changes = [
            'key' => $key,
            'before' => ['enabled' => true],
            'after' => ['enabled' => false],
        ];

        return Response::structured([
            'message' => "{$automation->label()}: desligada. Os emails que estavam à espera já não saem.",
            'key' => $key,
            'enabled' => false,
            ...($external ? ['note' => self::EXTERNAL_NOTE] : []),
        ]);
    }
}
