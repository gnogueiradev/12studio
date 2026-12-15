<?php

namespace App\Customers;

use App\Email\Suppressions;
use App\Marketing\Contacts;
use App\Marketing\Purchases;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\Tag;
use App\Models\User;
use App\Support\SearchText;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * A lista unica de pessoas, sem tabela propria: os clientes (`users`, nunca a
 * equipa), as inscricoes na newsletter (qualquer estado) e quem tem
 * encomendas validas, uma linha por pessoa. E a uniao dos `Contacts` com os
 * clientes sem email, que entram pela chave `#<id>`.
 *
 * A chave de pessoa:
 * - de um cliente, o email normalizado (`lower(trim(email))`) ou, sem email,
 *   `#<id>`;
 * - de uma inscricao, o email normalizado;
 * - de uma encomenda valida, a do cliente do `user_id` (se for um cliente);
 *   senao, o email normalizado da encomenda.
 *
 * Sai a chave vazia (ou nula: encomenda sem email nem cliente) e a de um email
 * da equipa. Os totais agrupam as encomendas pela chave, e cada encomenda tem
 * uma so: conta uma vez.
 *
 * Leitura so: tem o mesmo limite ASCII do `lower()` do SQLite que os
 * `Contacts` descrevem.
 */
class People
{
    /**
     * A origem de uma pessoa, uma so, por esta ordem: tem conta na loja
     * (`account`, a ficha com o email confirmado: registo, Google ou link);
     * so ficha (`record`, nascida numa compra ou no backoffice); comprou sem
     * ficha; so a newsletter.
     */
    public const ORIGINS = ['account', 'record', 'bought', 'newsletter'];

    /** `created`: a ficha mais nova primeiro (as pessoas sem ficha no fim). */
    public const SORTS = ['recent', 'name', 'created'];

    public const CUSTOMER_TYPES = ['particular', 'empresa'];

    /** Os filtros do `list` e do `originCounts`. Chave ausente: sem filtro. */
    public const FILTERS = ['search', 'origin', 'subscribed', 'in_customer_base', 'suppressed', 'customer_type', 'sales_channel', 'tag', 'sort'];

    /** Os filtros de valor fechado. */
    private const CHOICES = [
        'origin' => self::ORIGINS,
        'sort' => self::SORTS,
        'customer_type' => self::CUSTOMER_TYPES,
        'sales_channel' => Order::SALES_CHANNELS,
    ];

    /** A chave de pessoa de um cliente (`users`, sem alias). */
    private const USER_KEY = "coalesce(lower(trim(users.email)), '#' || users.id)";

    /**
     * A chave de pessoa de uma encomenda valida: a do cliente do `user_id`
     * (o join so apanha clientes); senao, o email da encomenda.
     */
    private const ORDER_KEY = "case when order_users.id is null then lower(trim(valid_orders.email)) else coalesce(lower(trim(order_users.email)), '#' || order_users.id) end";

    /** O email da pessoa: a chave, menos a `#<id>` de um cliente sem email. */
    private const EMAIL = 'case when account_users.id is not null and account_users.email is null then null else people.person_key end';

    private const ORIGIN = "case when accounts.id is not null and account_users.email_verified_at is not null then 'account' when accounts.id is not null then 'record' when totals.person_key is not null then 'bought' else 'newsletter' end";

    /** O que se le numa linha: o nome ou, sem nome, o email. */
    private const LABEL = 'lower(coalesce('.Contacts::NAME.', '.self::EMAIL.'))';

    public function __construct(private readonly Suppressions $suppressions) {}

    /**
     * A lista, por omissao pela ultima encomenda (as sem encomenda no fim) e
     * depois pelo nome ou email; `sort: name` so pelo nome ou email;
     * `sort: created` pela data da ficha, a mais nova primeiro. As flags
     * `inCustomerBase` e `suppression`, as etiquetas e o tipo calculam-se so
     * para a pagina devolvida.
     *
     * Os filtros `customer_type`, `sales_channel` e `tag` so apanham quem tem
     * ficha. O `sales_channel` e o dos Clientes de hoje: a ficha tem pelo
     * menos uma encomenda nesse canal, em qualquer estado (so os numeros da
     * linha contam as validas).
     *
     * Uma chave desconhecida ou um valor invalido dao InvalidArgumentException.
     *
     * @param  array<array-key, mixed>  $filters
     * @return LengthAwarePaginator<int, PersonRow>
     */
    public function list(array $filters, int $page, int $perPage = 25): LengthAwarePaginator
    {
        $filters = $this->validated($filters);
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $query = $this->query();
        $this->filter($query, $filters);

        $total = (clone $query)->count();

        $records = $this->sorted($query, $filters['sort'])->forPage($page, $perPage)->get();

        return new LengthAwarePaginator(
            $this->rows($records)->all(),
            $total,
            $perPage,
            $page,
            ['path' => Paginator::resolveCurrentPath()],
        );
    }

    /**
     * Quantas pessoas ha de cada origem, com todos os filtros menos o da
     * propria origem (senao todas as chips menos a ativa davam zero).
     *
     * @param  array<array-key, mixed>  $filters
     * @return array{account: int, record: int, bought: int, newsletter: int}
     */
    public function originCounts(array $filters): array
    {
        $filters = $this->validated($filters);
        $filters['origin'] = null;

        $query = $this->query();
        $this->filter($query, $filters);

        $counts = $query
            ->select([DB::raw(self::ORIGIN.' as origin'), DB::raw('count(*) as aggregate')])
            ->groupByRaw(self::ORIGIN)
            ->pluck('aggregate', 'origin');

        return [
            'account' => (int) ($counts['account'] ?? 0),
            'record' => (int) ($counts['record'] ?? 0),
            'bought' => (int) ($counts['bought'] ?? 0),
            'newsletter' => (int) ($counts['newsletter'] ?? 0),
        ];
    }

    /**
     * A linha de uma pessoa, a mesma que o `list` daria, ou null quando a
     * chave (um email, normalizado aqui, ou `#<userId>`) nao esta na uniao,
     * como a de um email da equipa.
     */
    public function find(string $key): ?PersonRow
    {
        $key = trim($key);

        if (preg_match('/^#(\d+)$/', $key, $matches) === 1) {
            $key = '#'.(int) $matches[1];
        } else {
            $key = PromoCode::normalizeEmail($key);

            if ($key === null) {
                return null;
            }
        }

        $record = $this->query()->where('people.person_key', $key)->first();

        return $record === null ? null : $this->rows(collect([$record]))->first();
    }

    /**
     * A linha de um cliente, pela chave calculada em SQL a partir da conta
     * (a mesma `USER_KEY` da lista), ou null (a equipa, ou um id que nao e
     * de um cliente). Sem passar pelo `normalizeEmail` do PHP: as maiusculas
     * nao-ASCII que o `lower()` do SQLite deixa ficar dariam outra chave.
     */
    public function findForUser(int $userId): ?PersonRow
    {
        $key = User::query()->customers()
            ->whereKey($userId)
            ->selectRaw(self::USER_KEY)
            ->toBase();

        $record = $this->query()->whereIn('people.person_key', $key)->first();

        return $record === null ? null : $this->rows(collect([$record]))->first();
    }

    /**
     * A uniao das chaves, com os agregados por LEFT JOIN a subconsultas
     * agrupadas (nada de subconsultas correlacionadas por linha).
     */
    private function query(): Builder
    {
        $customers = User::query()->customers()
            ->selectRaw(self::USER_KEY.' as person_key')
            ->toBase();

        $subscriptions = DB::table('newsletter_subscriptions')->selectRaw('lower(trim(email)) as person_key');

        $union = $customers
            ->union($subscriptions)
            ->union($this->personOrders()->select('person_key'));

        $staff = User::query()->staff()
            ->whereNotNull('email')
            ->selectRaw('lower(trim(email))')
            ->toBase();

        $totals = $this->personOrders()
            ->selectRaw('person_key, count(*) as orders_count, sum(total_cents) as total_cents, max(created_at) as last_order_at')
            ->groupBy('person_key');

        // O nome de quem nao tem ficha: o da encomenda valida mais recente.
        $latest = DB::query()
            ->fromSub(
                $this->personOrders()->selectRaw(
                    'person_key, customer_name, '
                    .'row_number() over (partition by person_key order by created_at desc, id desc) as position',
                ),
                'ranked',
            )
            ->where('position', 1)
            ->select(['person_key', 'customer_name']);

        // A ficha: para um email, a conta mais antiga com esse email (como nos
        // Contacts); para `#<id>`, esse id.
        $accounts = User::query()->customers()
            ->selectRaw(self::USER_KEY.' as person_key, min(users.id) as id')
            ->groupByRaw(self::USER_KEY)
            ->toBase();

        $subscribed = DB::table('newsletter_subscriptions')
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->selectRaw('lower(trim(email)) as email')
            ->distinct();

        // O `!= ''` tira tambem as chaves nulas.
        return DB::query()
            ->fromSub($union, 'people')
            ->where('people.person_key', '!=', '')
            ->whereNotIn('people.person_key', $staff)
            ->leftJoinSub($totals, 'totals', 'totals.person_key', '=', 'people.person_key')
            ->leftJoinSub($accounts, 'accounts', 'accounts.person_key', '=', 'people.person_key')
            ->leftJoin('users as account_users', 'account_users.id', '=', 'accounts.id')
            ->leftJoinSub($latest, 'latest', 'latest.person_key', '=', 'people.person_key')
            ->leftJoinSub($subscribed, 'subscribed', 'subscribed.email', '=', 'people.person_key')
            ->select([
                'people.person_key',
                'accounts.id as user_id',
                DB::raw(self::EMAIL.' as email'),
                DB::raw(Contacts::NAME.' as name'),
                DB::raw(self::ORIGIN.' as origin'),
                DB::raw('case when subscribed.email is null then 0 else 1 end as subscribed'),
                'account_users.customer_type',
                DB::raw('coalesce(totals.orders_count, 0) as orders_count'),
                DB::raw('coalesce(totals.total_cents, 0) as total_cents'),
                'totals.last_order_at',
                'account_users.created_at as created_at',
            ]);
    }

    /**
     * As encomendas validas, com e sem email, cada uma com a sua chave de
     * pessoa (`person_key`, nula se nao tem email nem cliente). O join so
     * apanha clientes: a encomenda de uma conta da equipa fica pelo email.
     */
    private function personOrders(): Builder
    {
        $orders = DB::query()
            ->fromSub(
                Purchases::validOrdersAllowingNoEmail()
                    ->select(['id', 'user_id', 'email', 'customer_name', 'total_cents', 'created_at'])
                    ->toBase(),
                'valid_orders',
            )
            ->leftJoinSub(
                User::query()->customers()->select(['id', 'email'])->toBase(),
                'order_users',
                'order_users.id',
                '=',
                'valid_orders.user_id',
            )
            ->selectRaw(self::ORDER_KEY.' as person_key, valid_orders.*');

        return DB::query()->fromSub($orders, 'person_orders')->whereNotNull('person_key');
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return array{search: string, origin: ?string, subscribed: ?bool, in_customer_base: ?bool, suppressed: ?bool, customer_type: ?string, sales_channel: ?string, tag: ?string, sort: string}
     */
    private function validated(array $filters): array
    {
        $unknown = array_diff(array_keys($filters), self::FILTERS);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Filtro de pessoas desconhecido: '.implode(', ', $unknown).'.');
        }

        $search = $filters['search'] ?? null;

        if ($search !== null && ! is_string($search)) {
            throw new InvalidArgumentException('A pesquisa e um texto.');
        }

        return [
            'search' => trim((string) $search),
            'origin' => $this->choice($filters, 'origin'),
            'subscribed' => $this->flag($filters, 'subscribed'),
            'in_customer_base' => $this->flag($filters, 'in_customer_base'),
            'suppressed' => $this->flag($filters, 'suppressed'),
            'customer_type' => $this->choice($filters, 'customer_type'),
            'sales_channel' => $this->choice($filters, 'sales_channel'),
            'tag' => $this->choice($filters, 'tag'),
            'sort' => $this->choice($filters, 'sort') ?? 'recent',
        ];
    }

    /**
     * Um filtro booleano: null se ausente. Como nos Contacts, um "talvez"
     * lido como false (ou um null como "sem filtro") trocava a lista em
     * silencio, e por isso recusa-se.
     *
     * @param  array<array-key, mixed>  $filters
     */
    private function flag(array $filters, string $name): ?bool
    {
        if (! array_key_exists($name, $filters)) {
            return null;
        }

        $value = $filters[$name];
        $bool = $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        if ($bool === null) {
            throw new InvalidArgumentException("O filtro {$name} e true ou false.");
        }

        return $bool;
    }

    /**
     * Um filtro de texto: null se ausente; um dos `CHOICES`, ou (a etiqueta)
     * um slug nao vazio.
     *
     * @param  array<array-key, mixed>  $filters
     */
    private function choice(array $filters, string $name): ?string
    {
        if (! array_key_exists($name, $filters)) {
            return null;
        }

        $value = $filters[$name];
        $allowed = self::CHOICES[$name] ?? null;

        if (! is_string($value) || $value === '' || ($allowed !== null && ! in_array($value, $allowed, true))) {
            throw new InvalidArgumentException("Valor invalido no filtro {$name}.");
        }

        return $value;
    }

    /**
     * @param  array{search: string, origin: ?string, subscribed: ?bool, in_customer_base: ?bool, suppressed: ?bool, customer_type: ?string, sales_channel: ?string, tag: ?string, sort: string}  $filters
     */
    private function filter(Builder $query, array $filters): void
    {
        $search = $filters['search'];

        if ($search !== '') {
            // O truque dos Contacts: o LIKE do SQLite so ignora as maiusculas
            // ASCII, e o termo vai como foi escrito e em minusculas. Com os
            // curingas escapados (SearchText).
            $lowered = mb_strtolower($search);

            $query->where(function (Builder $inner) use ($search, $lowered): void {
                SearchText::whereLike($inner, self::EMAIL, $search);
                SearchText::orWhereLike($inner, self::EMAIL, $lowered);
                SearchText::orWhereLike($inner, Contacts::NAME, $search);
                SearchText::orWhereLike($inner, 'lower('.Contacts::NAME.')', $lowered);
                SearchText::orWhereLike($inner, 'account_users.nif', $search);
            });
        }

        if ($filters['origin'] !== null) {
            $query->whereRaw(self::ORIGIN.' = ?', [$filters['origin']]);
        }

        if ($filters['subscribed'] !== null) {
            $filters['subscribed']
                ? $query->whereNotNull('subscribed.email')
                : $query->whereNull('subscribed.email');
        }

        if ($filters['in_customer_base'] !== null) {
            $base = CustomerBase::users()->selectRaw(self::USER_KEY)->toBase();

            $filters['in_customer_base']
                ? $query->whereIn('people.person_key', $base)
                : $query->whereNotIn('people.person_key', $base);
        }

        if ($filters['suppressed'] !== null) {
            // Sem o whereNotNull, um NOT IN com um null (os apagados) nao
            // devolvia ninguem.
            $suppressed = DB::table('email_suppressions')
                ->whereNotNull('email')
                ->selectRaw('lower(trim(email))');

            $filters['suppressed']
                ? $query->whereIn('people.person_key', $suppressed)
                : $query->whereNotIn('people.person_key', $suppressed);
        }

        if ($filters['customer_type'] !== null) {
            $query->where('account_users.customer_type', $filters['customer_type']);
        }

        if ($filters['sales_channel'] !== null) {
            // Como os Clientes de hoje (`whereHas('orders')`): uma encomenda
            // da ficha nesse canal, em qualquer estado.
            $query->whereIn(
                'account_users.id',
                DB::table('orders')
                    ->where('sales_channel', $filters['sales_channel'])
                    ->whereNotNull('user_id')
                    ->select('user_id'),
            );
        }

        if ($filters['tag'] !== null) {
            $query->whereIn(
                'account_users.id',
                DB::table('tag_user')
                    ->join('tags', 'tags.id', '=', 'tag_user.tag_id')
                    ->where('tags.scope', Tag::SCOPE_CUSTOMER)
                    ->where('tags.slug', $filters['tag'])
                    ->select('tag_user.user_id'),
            );
        }
    }

    private function sorted(Builder $query, string $sort): Builder
    {
        if ($sort === 'recent') {
            $query
                ->orderByRaw('totals.last_order_at is null')
                ->orderByDesc('totals.last_order_at');
        }

        if ($sort === 'created') {
            $query
                ->orderByRaw('account_users.created_at is null')
                ->orderByDesc('account_users.created_at');
        }

        return $query
            ->orderByRaw(self::LABEL)
            ->orderBy('people.person_key');
    }

    /**
     * As linhas, com as flags, o tipo e as etiquetas so destas pessoas.
     *
     * @param  Collection<int, stdClass>  $records
     * @return Collection<int, PersonRow>
     */
    private function rows(Collection $records): Collection
    {
        $keys = $records->map(fn (stdClass $record): string => (string) data_get($record, 'person_key'))->all();
        $userIds = $records->map(fn (stdClass $record): mixed => data_get($record, 'user_id'))->filter()->map(fn (mixed $id): int => (int) $id)->values()->all();

        $inBase = $keys === [] ? [] : CustomerBase::users()
            ->toBase()
            ->selectRaw(self::USER_KEY.' as person_key')
            ->whereIn(DB::raw(self::USER_KEY), $keys)
            ->pluck('person_key')
            ->flip()
            ->all();

        $tags = $userIds === [] ? [] : User::query()
            ->whereKey($userIds)
            ->with('tags:id,name')
            ->get(['id'])
            ->mapWithKeys(fn (User $user): array => [$user->id => array_values($user->tags->map(fn (Tag $tag): string => $tag->name)->all())])
            ->all();

        return $records->map(function (stdClass $record) use ($inBase, $tags): PersonRow {
            $key = (string) data_get($record, 'person_key');
            $userId = data_get($record, 'user_id');
            $userId = $userId === null ? null : (int) $userId;
            $email = data_get($record, 'email');
            $email = is_string($email) ? $email : null;
            $name = data_get($record, 'name');
            $customerType = data_get($record, 'customer_type');
            $lastOrderAt = data_get($record, 'last_order_at');
            $createdAt = data_get($record, 'created_at');

            return new PersonRow(
                key: $key,
                userId: $userId,
                email: $email,
                name: is_string($name) ? $name : null,
                // O ORIGIN so da estes tres valores.
                origin: match (data_get($record, 'origin')) {
                    'account' => 'account',
                    'record' => 'record',
                    'bought' => 'bought',
                    default => 'newsletter',
                },
                subscribed: (bool) data_get($record, 'subscribed'),
                inCustomerBase: array_key_exists($key, $inBase),
                suppression: $email === null ? null : $this->suppressions->reasonFor($email),
                customerType: is_string($customerType) ? $customerType : null,
                tags: $userId === null ? [] : ($tags[$userId] ?? []),
                ordersCount: (int) data_get($record, 'orders_count'),
                totalCents: (int) data_get($record, 'total_cents'),
                lastOrderAt: is_string($lastOrderAt) ? CarbonImmutable::parse($lastOrderAt) : null,
                createdAt: is_string($createdAt) ? CarbonImmutable::parse($createdAt) : null,
            );
        })->values();
    }
}
