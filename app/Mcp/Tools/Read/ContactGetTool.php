<?php

namespace App\Mcp\Tools\Read;

use App\Marketing\ContactKey;
use App\Marketing\Contacts;
use App\Mcp\Presenters\ContactPresenter;
use App\Mcp\Tools\StudioTool;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[Name('contact_get')]
#[Title('Ver contacto')]
#[Description('Ficha de um contacto, pela key que vem em contacts_list: o consentimento (de onde veio a inscrição e quando foi confirmada), as últimas 20 encomendas, os últimos 20 emails enviados ou adiados e as notas da equipa. O email e o nome vêm mascarados; telefone, NIF e morada nunca saem.')]
#[IsReadOnly]
#[IsIdempotent]
class ContactGetTool extends StudioTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->required()->max(1000)->description('A key do contacto, tal como vem em contacts_list.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'key' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $email = ContactKey::decode($data['key']);
        } catch (HttpExceptionInterface) {
            return Response::error('Chave de contacto inválida. Usa a key que vem em contacts_list.');
        }

        $profile = app(Contacts::class)->find($email);

        if ($profile === null) {
            return Response::error('Contacto não encontrado.');
        }

        return Response::structured(ContactPresenter::profile($profile));
    }
}
