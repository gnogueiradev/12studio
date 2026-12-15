<?php

namespace App\Http\Controllers\Admin;

use App\Customers\AccountErasure;
use App\Customers\People;
use App\Customers\PersonRow;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Http\Requests\Customer\StoreCustomerRequest;
use App\Http\Requests\Customer\UpdateCustomerRequest;
use App\Marketing\ContactKey;
use App\Models\Address;
use App\Models\Order;
use App\Models\Tag;
use App\Models\User;
use App\Services\CustomerService;
use App\Services\TagService;
use App\Support\QueryText;
use App\Support\ShortDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cliente = User::scopeCustomers() (nem admin nem equipa).
 *
 * Nao ha paginas de formulario: criar e editar acontecem os dois no modal da
 * listagem, como nos produtos. O formulario e o historico de encomendas, que
 * antes partilhavam a pagina `edit`, sao agora os dois separadores do modal.
 */
class CustomerController extends Controller
{
    public const PER_PAGE = 25;

    /** A origem do URL (`?origem=`) e a do `People`. */
    private const ORIGINS = ['com-ficha' => 'record', 'comprou' => 'bought', 'newsletter' => 'newsletter'];

    /** A ordem do URL (`?ordem=`) e a do `People`. */
    private const SORTS = ['recente' => 'recent', 'nome' => 'name'];

    public function __construct(
        private CustomerService $customerService,
        private TagService $tagService,
        private People $people,
    ) {}

    public function index(Request $request): Response
    {
        [$filters, $query] = $this->peopleFilters($request);

        $page = QueryText::query($request, 'page', '1');
        $page = ctype_digit($page) ? max(1, (int) $page) : 1;

        // Sem o `editar`: as ligacoes da paginacao nao reabrem o modal.
        $people = $this->people
            ->list($query, $page, self::PER_PAGE)
            ->appends(array_filter($filters, fn (string $value, string $name): bool => $value !== '' && ! ($name === 'ordem' && $value === 'recente'), ARRAY_FILTER_USE_BOTH))
            ->through(fn (PersonRow $row): array => $this->row($row));

        // Sem o filtro da origem: cada chip mostra o que daria se fosse a ativa.
        $originCounts = $this->people->originCounts($query);

        return Inertia::render('admin/clientes/index', [
            'customers' => $people,
            'originCounts' => $originCounts,
            'filters' => $filters,
            'stats' => $this->stats(),
            'tagSuggestions' => $this->tagService->suggestions(Tag::SCOPE_CUSTOMER),
            'tagOptions' => $this->tagService->optionsFor(Tag::SCOPE_CUSTOMER),
            'editing' => $this->editingCustomer($request),
        ]);
    }

    /**
     * A query string em portugues, lida sem confiar nela: um valor invalido
     * (`?origem=talvez`, um array, `?newsletter=2`) ignora-se em vez de chegar
     * ao `People::list`, que o recusava com uma excecao (um 500).
     *
     * @return array{0: array<string, string>, 1: array<string, mixed>} os filtros para a pagina (texto, '' sem filtro) e os do `People`
     */
    private function peopleFilters(Request $request): array
    {
        $text = fn (string $name): string => trim(QueryText::query($request, $name, ''));
        $choice = fn (string $name, array $allowed): string => in_array($text($name), $allowed, true) ? $text($name) : '';
        $flag = fn (string $name): string => in_array($text($name), ['1', '0'], true) ? $text($name) : '';

        $filters = [
            'search' => mb_substr($text('search'), 0, 120),
            'origem' => $choice('origem', array_keys(self::ORIGINS)),
            'newsletter' => $flag('newsletter'),
            'base' => $flag('base'),
            'suprimido' => $flag('suprimido'),
            'customer_type' => $choice('customer_type', People::CUSTOMER_TYPES),
            'sales_channel' => $choice('sales_channel', Order::SALES_CHANNELS),
            'tag' => mb_substr($text('tag'), 0, 120),
            'ordem' => $choice('ordem', array_keys(self::SORTS)) ?: 'recente',
        ];

        $query = [
            'search' => $filters['search'],
            'sort' => self::SORTS[$filters['ordem']],
        ];

        if ($filters['origem'] !== '') {
            $query['origin'] = self::ORIGINS[$filters['origem']];
        }

        foreach (['newsletter' => 'subscribed', 'base' => 'in_customer_base', 'suprimido' => 'suppressed'] as $name => $key) {
            if ($filters[$name] !== '') {
                $query[$key] = $filters[$name] === '1';
            }
        }

        foreach (['customer_type', 'sales_channel', 'tag'] as $name) {
            if ($filters[$name] !== '') {
                $query[$name] = $filters[$name];
            }
        }

        return [$filters, $query];
    }

    /**
     * Uma linha da lista. O `href` nunca leva o email: a ficha sem conta abre
     * pela `ContactKey`.
     *
     * @return array<string, mixed>
     */
    private function row(PersonRow $row): array
    {
        return [
            'key' => $row->key,
            'userId' => $row->userId,
            'email' => $row->email,
            'name' => $row->name,
            'origin' => $row->origin,
            'subscribed' => $row->subscribed,
            'inCustomerBase' => $row->inCustomerBase,
            'suppression' => $row->suppression,
            'customerType' => $row->customerType,
            'tags' => $row->tags,
            'ordersCount' => $row->ordersCount,
            'totalCents' => $row->totalCents,
            'lastOrderAt' => $row->lastOrderAt?->format('Y-m-d H:i'),
            'lastOrderAtShort' => ShortDate::of($row->lastOrderAt),
            'href' => $row->userId === null
                ? route('admin.marketing.contacts.show', ContactKey::encode($row->key), false)
                : $this->recordHref($row->userId),
        ];
    }

    /**
     * Para onde leva a linha de quem tem ficha. Ate a ficha ter pagina propria
     * (`admin.clientes.show`), e o modal de editar, por `?editar`.
     */
    private function recordHref(int $userId): string
    {
        return route('admin.clientes.index', ['editar' => $userId], false);
    }

    /**
     * O cliente que o modal esta a editar, ou null quando esta a criar.
     *
     * Vem por `?editar={id}` e nao pela linha da listagem: a linha nao traz
     * morada, nota interna nem historico, e alargar o `->through()` para os
     * trazer era carregar vinte moradas e vinte historicos de encomendas em
     * cada render da listagem para servir o unico que se abre.
     *
     * O modal pede-o com um recarregamento parcial (`only: ['editing']`). O
     * parametro fica no URL de proposito: e o que faz o modal reabrir no
     * cliente certo depois de gravar, e o que torna `/admin/clientes?editar=7`
     * um endereco que se pode partilhar. Mesmo mecanismo dos produtos.
     *
     * @return array<string, mixed>|null
     */
    private function editingCustomer(Request $request): ?array
    {
        $id = $request->query('editar');

        if ($id === null || ! ctype_digit((string) $id)) {
            return null;
        }

        $customer = User::query()
            ->customers()
            ->with(['addresses', 'tags'])
            ->find((int) $id);

        if ($customer === null) {
            return null;
        }

        // Da coleccao, nao do builder: um cliente pode nao ter morada.
        $address = $customer->addresses->first();

        return [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'email' => $customer->email,
                'customerType' => $customer->customer_type,
                'phone' => $customer->phone,
                'nif' => $customer->nif,
                'adminNote' => $customer->admin_note,
                // Nomes e nao ids: o TagInput nunca soube o que e uma chave
                // primaria, e e isso que o torna reutilizavel aqui sem tocar
                // numa linha do componente.
                'tags' => $customer->tags->pluck('name')->all(),
                ...$this->addressFields($address),
                'createdAt' => $customer->created_at?->format('Y-m-d'),
                'canDelete' => ! $customer->orders()->exists(),
                // Apagar a pedido do cliente (RGPD) e so do dono, como o
                // apagamento dos contactos.
                'canErase' => $request->user()?->isOwner() ?? false,
            ],
            'orders' => $customer->orders()
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (Order $order): array => [
                    'id' => $order->id,
                    'orderNumber' => $order->order_number,
                    'status' => $order->status,
                    'paymentStatus' => $order->payment_status,
                    'salesChannel' => $order->sales_channel,
                    'totalCents' => $order->total_cents,
                    'createdAt' => $order->created_at?->format('Y-m-d'),
                ])
                ->all(),
        ];
    }

    public function store(StoreCustomerRequest $request): RedirectResponse
    {
        $customer = $this->customerService->store($request->validated());

        $this->toast('Cliente criado.');

        // Para onde o admin quer ir a seguir. Fica fora do validated() porque
        // nao e um campo do cliente: e de quem submeteu. O modal manda 'list'
        // (fica onde estava, a ver o cliente novo na tabela) ou 'order' (a
        // checkbox "Criar encomenda a seguir" — a encomenda manual tem o seu
        // proprio seletor de cliente). Sem indicacao nenhuma, reabre o modal no
        // cliente acabado de criar, para lhe acabar a ficha.
        return match (QueryText::input($request, 'after')) {
            'order' => to_route('admin.encomendas.create'),
            'list' => to_route('admin.clientes.index'),
            default => to_route('admin.clientes.index', ['editar' => $customer->id]),
        };
    }

    public function update(UpdateCustomerRequest $request, User $customer): RedirectResponse
    {
        $this->ensureIsCustomer($customer);

        $this->customerService->update($customer, $request->validated());

        $this->toast('Cliente atualizado.');

        return to_route('admin.clientes.index');
    }

    /**
     * Hard delete so sem encomendas; com historico comercial o registo fica.
     */
    public function destroy(AdminActionRequest $request, User $customer): RedirectResponse
    {
        $this->ensureIsCustomer($customer);

        if (! $this->customerService->delete($customer)) {
            $this->toast('Este cliente tem encomendas — o registo não pode ser apagado.', 'error');

            return back();
        }

        $this->toast('Cliente apagado.');

        return to_route('admin.clientes.index');
    }

    /**
     * Apagar a conta a pedido do cliente (RGPD): sai mesmo com encomendas,
     * que ficam sem a conta ate ao prazo fiscal. Ver `AccountErasure`.
     */
    public function erase(AdminActionRequest $request, User $customer, AccountErasure $erasure): RedirectResponse
    {
        $this->ensureIsCustomer($customer);

        $erasure->erase($customer);

        $this->toast('Conta apagada. As encomendas ficam, sem os dados da conta.');

        return to_route('admin.clientes.index');
    }

    /**
     * Os quatro cartoes do topo. Nao respeitam os filtros de proposito: sao um
     * retrato da base de clientes, como os do painel — nao um resumo da tabela
     * que esta por baixo.
     *
     * @return array<string, int>
     */
    private function stats(): array
    {
        $customers = fn () => User::query()->customers();

        // Valor medio = quanto gastou, em media, um cliente que ja pagou
        // alguma coisa. Clientes sem encomenda paga ficam de fora: incluidos
        // como zero, o numero dizia mais sobre quantos contactos estao na
        // tabela do que sobre o que a loja vende.
        $paidTotals = $customers()
            ->withSum(
                ['orders as paid_total_cents' => fn ($query) => $query->where('payment_status', 'paid')],
                'total_cents',
            )
            ->get()
            ->pluck('paid_total_cents')
            ->filter(fn ($cents): bool => (int) $cents > 0);

        return [
            'total' => $customers()->count(),
            // Recorrente = comprou mais do que uma vez.
            'recurring' => $customers()->has('orders', '>=', 2)->count(),
            'newThisMonth' => $customers()->where('created_at', '>=', CarbonImmutable::now()->startOfMonth())->count(),
            'averagePaidCents' => $paidTotals->isEmpty() ? 0 : (int) round($paidTotals->avg()),
        ];
    }

    /**
     * Um cliente pode nao ter morada — no backoffice cria-se um cliente so com
     * o nome. O formulario recebe sempre as mesmas chaves, vazias quando nao
     * ha.
     *
     * @return array<string, string|null>
     */
    private function addressFields(?Address $address): array
    {
        return [
            'line1' => $address?->line1,
            'line2' => $address?->line2,
            'postalCode' => $address?->postal_code,
            'city' => $address?->city,
            'country' => $address === null ? 'PT' : $address->country,
        ];
    }

    /**
     * A rota resolve qualquer User; a equipa (admins e producao, ativos ou
     * desativados) nao se gere por aqui — gere-se em /admin/utilizadores.
     */
    private function ensureIsCustomer(User $customer): void
    {
        abort_if($customer->isStaff(), 404);
    }
}
