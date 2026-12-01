<?php

namespace App\Mcp\Tools\Read;

use App\Marketing\ContactRow;
use App\Marketing\Contacts;
use App\Mcp\Presenters\ContactPresenter;
use App\Mcp\Tools\Concerns\Paginates;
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

#[Name('contacts_list')]
#[Title('Listar contactos')]
#[Description('Contactos de marketing (clientes com conta, inscritos na newsletter e quem comprou), pela encomenda mais recente. O email vem mascarado e o nome só com o primeiro nome e a inicial. Não há pesquisa por email nem por nome. Filtra por subscribed (inscrito), in_customer_base (na base de clientes) e suppressed (com supressão); só entra no filtro o que indicares. Para a ficha, usa contact_get com a key.')]
#[IsReadOnly]
#[IsIdempotent]
class ContactsListTool extends StudioTool
{
    use Paginates;

    public function schema(JsonSchema $schema): array
    {
        return [
            'subscribed' => $schema->boolean()->description('true: só inscritos na newsletter; false: só os que não estão.'),
            'in_customer_base' => $schema->boolean()->description('true: só quem está na base de clientes; false: só quem não está.'),
            'suppressed' => $schema->boolean()->description('true: só emails com supressão; false: só os sem supressão.'),
            ...$this->paginationSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'subscribed' => ['nullable', 'boolean'],
            'in_customer_base' => ['nullable', 'boolean'],
            'suppressed' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::PER_PAGE_MAX],
        ]);

        // So as chaves dadas, e como booleanos a serio: o Contacts::list
        // recusa null e chaves que nao conhece. Sem pesquisa, de proposito:
        // com prefixos o modelo desmascarava um email letra a letra.
        $filters = [];

        foreach (Contacts::FILTERS as $key) {
            if (isset($data[$key])) {
                $filters[$key] = filter_var($data[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }

        $page = app(Contacts::class)->list(
            null,
            (int) ($data['page'] ?? 1),
            (int) ($data['per_page'] ?? self::PER_PAGE_DEFAULT),
            $filters,
        );

        return Response::structured([
            'contacts' => collect($page->items())
                ->map(fn (ContactRow $row): array => ContactPresenter::row($row))
                ->all(),
            'pagination' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }
}
