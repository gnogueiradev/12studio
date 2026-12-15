<?php

namespace App\Marketing;

use App\Customers\CustomerBase;
use App\Email\Suppressions;
use App\Models\ContactNote;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Os contactos do CRM, sem tabela propria: uma vista de leitura sobre os
 * clientes com conta (`users`, nunca a equipa), as inscricoes na newsletter
 * (qualquer estado) e as encomendas pagas, pelo email normalizado
 * (`lower(trim(email))`). Os emails da equipa saem mesmo que aparecam numa
 * inscricao ou numa encomenda.
 *
 * As encomendas contam (para os totais e para entrar na uniao) so se estao
 * pagas e nem canceladas nem reembolsadas. Os totais calculam-se ao ler.
 *
 * Limite conhecido: o `lower()` do SQLite so trata ASCII, e o
 * `PromoCode::normalizeEmail` tambem faz NFC e minusculas multibyte. Um email
 * com acentos ou maiusculas nao-ASCII na parte local pode aparecer em duas
 * linhas, e o `find` com a forma normalizada pelo PHP pode nao o encontrar.
 * Nao se resolve nesta fase.
 */
class Contacts
{
    /** Os filtros do `list`. Chave ausente: sem filtro; true/false: so / exceto. */
    public const FILTERS = ['subscribed', 'in_customer_base', 'suppressed'];

    /** Quantos emails da caixa de saida mostra a ficha. */
    public const PROFILE_EMAILS = 100;

    /**
     * O nome do contacto: o da conta, ou o da encomenda paga mais recente.
     * Uma conta nascida num checkout de convidado leva por nome o que vem
     * antes do @ (`User::givenName()`), que nao e um nome: conta como nenhum.
     * A comparacao e a mesma, exata e sem trim, para as duas nao divergirem.
     *
     * Publica para a lista de pessoas (`App\Customers\People`) usar a mesma
     * regra: pede os aliases `account_users` (a conta) e `latest` (a
     * encomenda valida mais recente, com `customer_name`).
     */
    public const NAME = "coalesce(nullif(account_users.name, substr(account_users.email, 1, instr(account_users.email, '@') - 1)), latest.customer_name)";

    public function __construct(private readonly Suppressions $suppressions) {}

    /**
     * A lista, pela ultima encomenda (as sem encomenda no fim) e depois pelo
     * email. A pesquisa procura no email ou no nome. As flags `inCustomerBase`
     * e `suppression` calculam-se so para a pagina devolvida.
     *
     * O filtro `suppressed` compara com `email_suppressions.email`: quem foi
     * apagado (erasure) so tem la o hash, e por isso nunca aparece em
     * `suppressed: true` (e aparece em `suppressed: false`). A flag
     * `suppression` da linha compara pelo hash e mostra-o na mesma.
     *
     * Os valores dos filtros leem-se como booleanos (`"false"`, `"0"`, `0`
     * tambem, como chegam de uma query string); um valor que nao o e (ou
     * null) e uma chave desconhecida dao InvalidArgumentException.
     *
     * Limite da pesquisa no nome: o LIKE do SQLite so ignora as maiusculas
     * ASCII. Compara-se o termo como foi escrito e tambem em minusculas, o
     * que apanha "Álvaro" em "Álvaro Sá" e "Élia" em "élia costa", mas nao
     * "álvaro" nem "ÁLVARO" em "Álvaro Sá".
     *
     * @param  array<string, mixed>  $filters  `subscribed`, `in_customer_base`, `suppressed`
     * @return LengthAwarePaginator<int, ContactRow>
     */
    public function list(?string $search, int $page, int $perPage = 25, array $filters = []): LengthAwarePaginator
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $query = $this->query();
        $this->search($query, $search);
        $this->filter($query, $filters);

        $total = (clone $query)->count();

        $records = $this->sorted($query)->forPage($page, $perPage)->get();

        return new LengthAwarePaginator(
            $this->rows($records)->all(),
            $total,
            $perPage,
            $page,
            ['path' => Paginator::resolveCurrentPath()],
        );
    }

    /**
     * A ficha de um contacto, ou null quando o email nao esta na uniao. As
     * encomendas sao todas as do email (canceladas e por pagar tambem, com o
     * estado), embora os totais da linha so contem as validas.
     */
    public function find(string $email): ?ContactProfile
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null) {
            return null;
        }

        $record = $this->query()->where('contacts.email', $email)->first();

        if ($record === null) {
            return null;
        }

        $row = $this->rows(collect([$record]))->firstOrFail();

        return new ContactProfile(
            row: $row,
            user: User::query()->customers()
                ->whereRaw('lower(trim(email)) = ?', [$email])
                ->orderBy('id')
                ->first(),
            subscription: NewsletterSubscription::query()
                ->whereRaw('lower(trim(email)) = ?', [$email])
                ->orderBy('id')
                ->first(),
            orders: Order::query()
                ->whereRaw('lower(trim(email)) = ?', [$email])
                ->select(['id', 'order_number', 'created_at', 'total_cents', 'status', 'payment_status', 'attribution_source_type', 'attribution_source_id'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get(),
            emails: OutboundEmail::query()
                ->where('email', $email)
                // Os cliques por email numa so consulta (sem N+1).
                ->withSum('links as clicks_total', 'clicks')
                ->withMin('links as first_clicked_at', 'first_clicked_at')
                ->withMax('links as last_clicked_at', 'last_clicked_at')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(self::PROFILE_EMAILS)
                ->get(),
            notes: ContactNote::query()
                ->where('email', $email)
                ->with('author:id,name')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get(),
        );
    }

    /**
     * Dos emails recebidos (ja normalizados), os que estao na uniao dos
     * contactos, sem a equipa. Uma so consulta.
     *
     * @param  list<string>  $emails
     * @return list<string>
     */
    public function known(array $emails): array
    {
        return array_keys($this->knownNames($emails));
    }

    /**
     * O mesmo que `known`, com o nome de cada um (null sem nome), pelo email.
     * Uma so consulta.
     *
     * @param  list<string>  $emails
     * @return array<string, string|null>
     */
    public function knownNames(array $emails): array
    {
        $emails = array_values(array_unique($emails));

        if ($emails === []) {
            return [];
        }

        $names = [];

        foreach ($this->query()->whereIn('contacts.email', $emails)->get() as $record) {
            $name = data_get($record, 'name');
            $names[(string) data_get($record, 'email')] = is_string($name) ? $name : null;
        }

        return $names;
    }

    /**
     * A uniao dos emails, com os agregados das encomendas por LEFT JOIN a
     * subconsultas agrupadas (nada de subconsultas correlacionadas por linha).
     */
    private function query(): Builder
    {
        $customers = User::query()->customers()
            ->whereNotNull('email')
            ->selectRaw('lower(trim(email)) as email')
            ->toBase();

        $subscriptions = DB::table('newsletter_subscriptions')->selectRaw('lower(trim(email)) as email');

        $union = $customers
            ->union($subscriptions)
            ->union($this->validOrders()->selectRaw('lower(trim(email)) as email'));

        $staff = User::query()->staff()
            ->whereNotNull('email')
            ->selectRaw('lower(trim(email))')
            ->toBase();

        $totals = $this->validOrders()
            ->selectRaw('lower(trim(email)) as email, count(*) as orders_count, sum(total_cents) as total_cents, max(created_at) as last_order_at')
            ->groupByRaw('lower(trim(email))');

        // O nome de quem nao tem conta: o da encomenda valida mais recente.
        // O row_number() precisa do SQLite 3.25+ (ou MySQL 8).
        $latest = DB::query()
            ->fromSub(
                $this->validOrders()->selectRaw(
                    'lower(trim(email)) as email, customer_name, '
                    .'row_number() over (partition by lower(trim(email)) order by created_at desc, id desc) as position',
                ),
                'ranked',
            )
            ->where('position', 1)
            ->select(['email', 'customer_name']);

        // Duas contas que so diferem nas maiusculas: fica a mais antiga.
        $accounts = User::query()->customers()
            ->whereNotNull('email')
            ->selectRaw('lower(trim(email)) as email, min(id) as id')
            ->groupByRaw('lower(trim(email))')
            ->toBase();

        $subscribed = DB::table('newsletter_subscriptions')
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->selectRaw('lower(trim(email)) as email')
            ->distinct();

        return DB::query()
            ->fromSub($union, 'contacts')
            ->where('contacts.email', '!=', '')
            ->whereNotIn('contacts.email', $staff)
            ->leftJoinSub($totals, 'totals', 'totals.email', '=', 'contacts.email')
            ->leftJoinSub($accounts, 'accounts', 'accounts.email', '=', 'contacts.email')
            ->leftJoin('users as account_users', 'account_users.id', '=', 'accounts.id')
            ->leftJoinSub($latest, 'latest', 'latest.email', '=', 'contacts.email')
            ->leftJoinSub($subscribed, 'subscribed', 'subscribed.email', '=', 'contacts.email')
            ->select([
                'contacts.email',
                DB::raw(self::NAME.' as name'),
                DB::raw('case when subscribed.email is null then 0 else 1 end as subscribed'),
                DB::raw('coalesce(totals.orders_count, 0) as orders_count'),
                DB::raw('coalesce(totals.total_cents, 0) as total_cents'),
                'totals.last_order_at',
            ]);
    }

    /** As encomendas que contam (`Purchases::validOrders`), como query base. */
    private function validOrders(): Builder
    {
        return Purchases::validOrders()->toBase();
    }

    private function search(Builder $query, ?string $search): void
    {
        $search = trim((string) $search);

        if ($search === '') {
            return;
        }

        // O LIKE do SQLite so ignora as maiusculas ASCII (como nas outras
        // pesquisas do backoffice): o termo vai como foi escrito, para
        // "Álvaro" em "Álvaro Sá", e em minusculas, para "Élia" em "élia".
        $typed = '%'.$search.'%';
        $lowered = '%'.mb_strtolower($search).'%';

        $query->where(fn (Builder $inner) => $inner
            ->where('contacts.email', 'like', $typed)
            ->orWhere('contacts.email', 'like', $lowered)
            ->orWhereRaw(self::NAME.' like ?', [$typed])
            ->orWhereRaw('lower('.self::NAME.') like ?', [$lowered]));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filter(Builder $query, array $filters): void
    {
        $unknown = array_diff(array_keys($filters), self::FILTERS);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Filtro de contactos desconhecido: '.implode(', ', $unknown).'.');
        }

        // Um "talvez" lido como false (ou um null como "sem filtro") trocava
        // em silencio a lista que se exporta.
        $filters = array_map(function (mixed $value): bool {
            $bool = $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

            if ($bool === null) {
                throw new InvalidArgumentException('Os filtros de contactos sao true ou false.');
            }

            return $bool;
        }, $filters);

        if (array_key_exists('subscribed', $filters)) {
            $filters['subscribed']
                ? $query->whereNotNull('subscribed.email')
                : $query->whereNull('subscribed.email');
        }

        if (array_key_exists('in_customer_base', $filters)) {
            $base = CustomerBase::users()
                ->whereNotNull('users.email')
                ->selectRaw('lower(trim(users.email))')
                ->toBase();

            $filters['in_customer_base']
                ? $query->whereIn('contacts.email', $base)
                : $query->whereNotIn('contacts.email', $base);
        }

        if (array_key_exists('suppressed', $filters)) {
            // Sem o whereNotNull, um NOT IN com um null (os apagados) nao
            // devolvia ninguem.
            $suppressed = DB::table('email_suppressions')
                ->whereNotNull('email')
                ->selectRaw('lower(trim(email))');

            $filters['suppressed']
                ? $query->whereIn('contacts.email', $suppressed)
                : $query->whereNotIn('contacts.email', $suppressed);
        }
    }

    private function sorted(Builder $query): Builder
    {
        return $query
            ->orderByRaw('totals.last_order_at is null')
            ->orderByDesc('totals.last_order_at')
            ->orderBy('contacts.email');
    }

    /**
     * As linhas, com as flags calculadas so para estes emails.
     *
     * @param  Collection<int, stdClass>  $records
     * @return Collection<int, ContactRow>
     */
    private function rows(Collection $records): Collection
    {
        $emails = $records->map(fn (stdClass $record): string => (string) data_get($record, 'email'))->all();

        $inBase = $emails === [] ? [] : CustomerBase::users()
            ->whereIn(DB::raw('lower(trim(users.email))'), $emails)
            ->pluck('users.email')
            ->map(fn (?string $email): string => (string) PromoCode::normalizeEmail($email))
            ->flip()
            ->all();

        return $records->map(function (stdClass $record) use ($inBase): ContactRow {
            $email = (string) data_get($record, 'email');
            $name = data_get($record, 'name');
            $lastOrderAt = data_get($record, 'last_order_at');

            return new ContactRow(
                email: $email,
                name: is_string($name) ? $name : null,
                subscribed: (bool) data_get($record, 'subscribed'),
                inCustomerBase: array_key_exists($email, $inBase),
                suppression: $this->suppressions->reasonFor($email),
                ordersCount: (int) data_get($record, 'orders_count'),
                totalCents: (int) data_get($record, 'total_cents'),
                lastOrderAt: is_string($lastOrderAt) ? CarbonImmutable::parse($lastOrderAt) : null,
            );
        })->values();
    }
}
