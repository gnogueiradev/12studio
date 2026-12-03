<?php

namespace App\Campaigns;

use App\Email\EmailFamily;
use App\Marketing\Purchases;
use App\Models\Category;
use App\Models\NewsletterSubscription;
use App\Models\Product;
use App\Models\User;
use App\Newsletter\NewsletterTopics;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;

/**
 * O segmento "a medida": de 1 a 10 condicoes sobre a pessoa do destinatario,
 * combinadas com "todas" (`all`) ou "qualquer uma" (`any`). Grava-se em
 * `newsletters.segment` como `{key: 'custom', match, rules: [{field, op?, value}]}`.
 *
 * Nunca alarga a audiencia: so filtra a populacao base do tipo (as inscricoes
 * confirmadas com o tema, nos de marketing; a base de clientes, nos de
 * clientes). Quem fica de fora de uma condicao nao entra; quem esta fora da
 * base continua fora da base, como em qualquer segmento. A avaliacao corre no
 * `CampaignAudience` (`keep`), o mesmo codigo da contagem e do envio.
 *
 * Tudo se compara pelo email normalizado. Uma compra e a de sempre
 * (`Purchases::validOrders`, a mesma do CRM e dos segmentos prontos): uma
 * encomenda paga, de qualquer canal, nem cancelada nem reembolsada. Quem nunca comprou tem 0 compras, 0 gastos e
 * nenhuma "ultima compra" (nem "ha mais de N dias" nem "nos ultimos N dias"
 * a apanha). Uma conta e a de um cliente (nunca a equipa).
 *
 * As consultas fazem-se por lotes de 500 pessoas, nunca uma por pessoa.
 *
 * @phpstan-type Person array{email: string, subscription_id: int|null, in_base: bool}
 * @phpstan-type Rule array{field: string, op?: string, value: int|bool|string}
 * @phpstan-type Custom array{key: string, match: string, rules: list<Rule>}
 */
final class CustomSegment
{
    public const MATCH_ALL = 'all';

    public const MATCH_ANY = 'any';

    public const MAX_RULES = 10;

    public const BOUGHT_CATEGORY = 'bought_category';

    public const NOT_BOUGHT_CATEGORY = 'not_bought_category';

    public const BOUGHT_PRODUCT = 'bought_product';

    public const NOT_BOUGHT_PRODUCT = 'not_bought_product';

    public const ORDERS_COUNT = 'orders_count';

    public const TOTAL_SPENT = 'total_spent';

    public const LAST_ORDER_DAYS = 'last_order_days';

    public const HAS_ACCOUNT = 'has_account';

    public const SUBSCRIBED_DAYS = 'subscribed_days';

    public const TOPIC = 'topic';

    public const INVALID_MATCH = 'Escolhe se vale "todas" ou "qualquer uma" das condições.';

    public const INVALID_RULES = 'Junta entre 1 e 10 condições.';

    public const INVALID_FIELD = 'Escolhe uma condição que exista.';

    public const FIELD_NOT_FOR_TYPE = 'Esta condição não serve para este tipo de campanha.';

    public const INVALID_OP = 'Escolhe uma comparação válida para esta condição.';

    public const INVALID_VALUE = 'Põe um valor válido nesta condição.';

    public const UNKNOWN_CATEGORY = 'Escolhe uma categoria que exista.';

    public const UNKNOWN_PRODUCT = 'Escolhe um produto que exista.';

    private const CHUNK = 500;

    private const COMPARE = ['gte', 'lte'];

    private const WINDOW = ['within', 'before'];

    /**
     * Cada condicao: a comparacao (se tiver), o valor e se so serve nos tipos
     * de marketing.
     *
     * @var array<string, array{ops: list<string>|null, value: string, marketing: bool}>
     */
    private const FIELDS = [
        self::BOUGHT_CATEGORY => ['ops' => null, 'value' => 'category', 'marketing' => false],
        self::NOT_BOUGHT_CATEGORY => ['ops' => null, 'value' => 'category', 'marketing' => false],
        self::BOUGHT_PRODUCT => ['ops' => null, 'value' => 'product', 'marketing' => false],
        self::NOT_BOUGHT_PRODUCT => ['ops' => null, 'value' => 'product', 'marketing' => false],
        self::ORDERS_COUNT => ['ops' => self::COMPARE, 'value' => 'count', 'marketing' => false],
        self::TOTAL_SPENT => ['ops' => self::COMPARE, 'value' => 'cents', 'marketing' => false],
        self::LAST_ORDER_DAYS => ['ops' => self::WINDOW, 'value' => 'days', 'marketing' => false],
        self::HAS_ACCOUNT => ['ops' => null, 'value' => 'bool', 'marketing' => false],
        self::SUBSCRIBED_DAYS => ['ops' => self::WINDOW, 'value' => 'days', 'marketing' => true],
        self::TOPIC => ['ops' => null, 'value' => 'topic', 'marketing' => true],
    ];

    /** Os limites dos valores numericos (inclusive). */
    private const RANGES = ['count' => [0, 1000], 'cents' => [0, 10_000_000], 'days' => [1, 3650]];

    /**
     * O segmento limpo: so o que cada condicao usa. Cada erro sai no caminho
     * do campo (`segment.match`, `segment.rules`, `segment.rules.2.value`...),
     * todos de uma vez.
     *
     * @param  array<array-key, mixed>  $segment
     * @return Custom
     *
     * @throws ValidationException
     */
    public static function clean(string $type, array $segment): array
    {
        $errors = [];
        $match = $segment['match'] ?? self::MATCH_ALL;

        if (! in_array($match, [self::MATCH_ALL, self::MATCH_ANY], true)) {
            $errors['segment.match'] = self::INVALID_MATCH;
            $match = self::MATCH_ALL;
        }

        $raw = $segment['rules'] ?? null;

        if (! is_array($raw) || count($raw) < 1 || count($raw) > self::MAX_RULES) {
            throw ValidationException::withMessages([...$errors, 'segment.rules' => self::INVALID_RULES]);
        }

        $rules = [];

        foreach (array_values($raw) as $index => $rule) {
            $rules[] = self::cleanRule($type, is_array($rule) ? $rule : [], $index, $errors);
        }

        self::checkExisting($rules, $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        /** @var list<Rule> $rules */
        return ['key' => CampaignSegment::CUSTOM, 'match' => (string) $match, 'rules' => $rules];
    }

    /**
     * A frase do segmento: "A medida: compraram Candeeiros e gastaram pelo
     * menos 50 €". Os nomes lidos em duas consultas, nunca uma por condicao.
     *
     * @param  array<array-key, mixed>  $segment  um segmento ja limpo
     */
    public static function describe(array $segment): string
    {
        $rules = array_values(array_filter((array) ($segment['rules'] ?? []), 'is_array'));
        $categories = self::names(Category::query(), self::ids($rules, [self::BOUGHT_CATEGORY, self::NOT_BOUGHT_CATEGORY]));
        $products = self::names(Product::query()->withTrashed(), self::ids($rules, [self::BOUGHT_PRODUCT, self::NOT_BOUGHT_PRODUCT]));

        $phrases = array_map(fn (array $rule): string => self::phrase($rule, $categories, $products), $rules);
        $joiner = ($segment['match'] ?? self::MATCH_ALL) === self::MATCH_ANY ? ' ou ' : ' e ';
        $last = array_pop($phrases);
        $text = $phrases === [] ? (string) $last : implode(', ', $phrases).$joiner.$last;

        return 'À medida: '.$text;
    }

    /**
     * Quem fica: as pessoas (ja na populacao base do tipo) que cumprem as
     * condicoes. Nunca devolve ninguem que nao viesse em `$people`, e deixa
     * o `in_base` como estava. Os agregados leem-se por lotes de 500.
     *
     * @param  Generator<int, Person>  $people
     * @param  array<array-key, mixed>  $segment  um segmento ja limpo
     * @return Generator<int, Person>
     */
    public static function keep(Generator $people, array $segment): Generator
    {
        /** @var list<Rule> $rules */
        $rules = array_values((array) ($segment['rules'] ?? []));
        $any = ($segment['match'] ?? self::MATCH_ALL) === self::MATCH_ANY;
        $needs = array_values(array_unique(array_column($rules, 'field')));

        foreach (LazyCollection::make(fn () => yield from $people)->chunk(self::CHUNK) as $chunk) {
            $batch = $chunk->values()->all();
            $facts = self::facts($batch, $needs);

            foreach ($batch as $person) {
                $own = self::factsOf($person, $facts);
                $results = array_map(fn (array $rule): bool => self::passes($rule, $own), $rules);

                if ($any ? in_array(true, $results, true) : ! in_array(false, $results, true)) {
                    yield $person;
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $rule
     * @param  array<string, string>  $errors
     * @return Rule
     */
    private static function cleanRule(string $type, array $rule, int $index, array &$errors): array
    {
        $field = $rule['field'] ?? null;
        $path = "segment.rules.{$index}";
        $clean = ['field' => is_string($field) ? $field : '', 'value' => 0];
        $op = null;

        if (! is_string($field) || ! isset(self::FIELDS[$field])) {
            $errors["{$path}.field"] = self::INVALID_FIELD;

            return $clean;
        }

        $definition = self::FIELDS[$field];

        if ($definition['marketing'] && CampaignType::family($type) !== EmailFamily::MARKETING) {
            $errors["{$path}.field"] = self::FIELD_NOT_FOR_TYPE;

            return $clean;
        }

        if ($definition['ops'] !== null) {
            $op = $rule['op'] ?? null;

            if (! is_string($op) || ! in_array($op, $definition['ops'], true)) {
                $errors["{$path}.op"] = self::INVALID_OP;

                return $clean;
            }

        }

        $value = self::value($definition['value'], $rule['value'] ?? null);

        if ($value === null) {
            $errors["{$path}.value"] = $definition['value'] === 'category' ? self::UNKNOWN_CATEGORY
                : ($definition['value'] === 'product' ? self::UNKNOWN_PRODUCT : self::INVALID_VALUE);

            return $clean;
        }

        // Pela ordem de sempre: campo, comparacao (se tem), valor.
        return $op === null
            ? ['field' => $field, 'value' => $value]
            : ['field' => $field, 'op' => $op, 'value' => $value];
    }

    /**
     * O valor no tipo certo, ou null se nao serve (a existencia das
     * categorias e dos produtos confirma-se a seguir, numa so consulta).
     */
    private static function value(string $kind, mixed $raw): int|bool|string|null
    {
        if ($kind === 'bool') {
            return match (true) {
                $raw === true, $raw === 1, $raw === '1', $raw === 'true' => true,
                $raw === false, $raw === 0, $raw === '0', $raw === 'false' => false,
                default => null,
            };
        }

        if ($kind === 'topic') {
            return is_string($raw) && in_array($raw, NewsletterTopics::ALL, true) ? $raw : null;
        }

        // Um inteiro, ou os digitos de um formulario; um true nao e o 1.
        $int = is_int($raw) || (is_string($raw) && preg_match('/^-?\d+$/', $raw) === 1)
            ? (int) $raw
            : null;

        if ($int === null) {
            return null;
        }

        [$min, $max] = self::RANGES[$kind] ?? [1, PHP_INT_MAX];

        return $int >= $min && $int <= $max ? $int : null;
    }

    /**
     * As categorias e os produtos das condicoes existem? Duas consultas, as
     * condicoes que ja falharam ficam como estao.
     *
     * @param  list<Rule>  $rules
     * @param  array<string, string>  $errors
     */
    private static function checkExisting(array $rules, array &$errors): void
    {
        foreach ([
            [[self::BOUGHT_CATEGORY, self::NOT_BOUGHT_CATEGORY], Category::query(), self::UNKNOWN_CATEGORY],
            [[self::BOUGHT_PRODUCT, self::NOT_BOUGHT_PRODUCT], Product::query(), self::UNKNOWN_PRODUCT],
        ] as [$fields, $query, $message]) {
            $ids = [];

            foreach ($rules as $index => $rule) {
                if (in_array($rule['field'], $fields, true) && ! isset($errors["segment.rules.{$index}.value"]) && is_int($rule['value'])) {
                    $ids[$index] = $rule['value'];
                }
            }

            if ($ids === []) {
                continue;
            }

            $found = $query->whereIn('id', array_values(array_unique($ids)))->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            foreach ($ids as $index => $id) {
                if (! in_array($id, $found, true)) {
                    $errors["segment.rules.{$index}.value"] = $message;
                }
            }
        }
    }

    /**
     * O que se precisa saber de um lote, em poucas consultas (so as que as
     * condicoes pedem): as compras (contagem, gasto, ultima), o que se
     * comprou, as contas e as inscricoes.
     *
     * @param  array<int, Person>  $batch
     * @param  list<string>  $needs  os campos usados
     * @return array{orders: array<string, array{count: int, spent: int, last: string|null}>, categories: array<string, array<int, true>>, products: array<string, array<int, true>>, accounts: array<string, true>, subscriptions: array<int, NewsletterSubscription>}
     */
    private static function facts(array $batch, array $needs): array
    {
        $expression = Purchases::emailExpression();
        $emails = array_values(array_unique(array_map(fn (array $person): string => $person['email'], $batch)));
        $facts = ['orders' => [], 'categories' => [], 'products' => [], 'accounts' => [], 'subscriptions' => []];

        if (array_intersect($needs, [self::ORDERS_COUNT, self::TOTAL_SPENT, self::LAST_ORDER_DAYS]) !== []) {
            $rows = Purchases::validOrders()
                ->whereIn(DB::raw($expression), $emails)
                ->selectRaw($expression.' as email, count(*) as orders_count, sum(total_cents) as spent, max(coalesce(paid_at, created_at)) as last_at')
                ->groupByRaw($expression)
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $facts['orders'][(string) data_get($row, 'email')] = [
                    'count' => (int) data_get($row, 'orders_count'),
                    'spent' => (int) data_get($row, 'spent'),
                    'last' => data_get($row, 'last_at') === null ? null : (string) data_get($row, 'last_at'),
                ];
            }
        }

        if (array_intersect($needs, [self::BOUGHT_CATEGORY, self::NOT_BOUGHT_CATEGORY, self::BOUGHT_PRODUCT, self::NOT_BOUGHT_PRODUCT]) !== []) {
            $orders = Purchases::validOrders()
                ->whereIn(DB::raw($expression), $emails)
                ->selectRaw('id, '.$expression.' as email')
                ->toBase();

            $rows = DB::query()
                ->fromSub($orders, 'shop')
                ->join('order_items', 'order_items.order_id', '=', 'shop.id')
                ->join('variants', 'variants.id', '=', 'order_items.variant_id')
                ->join('products', 'products.id', '=', 'variants.product_id')
                ->select(['shop.email', 'products.id as product_id', 'products.category_id'])
                ->distinct()
                ->get();

            foreach ($rows as $row) {
                $email = (string) data_get($row, 'email');
                $facts['products'][$email][(int) data_get($row, 'product_id')] = true;

                if (data_get($row, 'category_id') !== null) {
                    $facts['categories'][$email][(int) data_get($row, 'category_id')] = true;
                }
            }
        }

        if (in_array(self::HAS_ACCOUNT, $needs, true)) {
            $rows = User::query()
                ->scopes('customers')
                ->whereIn(DB::raw($expression), $emails)
                ->selectRaw($expression.' as email')
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $facts['accounts'][(string) data_get($row, 'email')] = true;
            }
        }

        if (array_intersect($needs, [self::SUBSCRIBED_DAYS, self::TOPIC]) !== []) {
            $ids = array_values(array_filter(array_map(fn (array $person): ?int => $person['subscription_id'], $batch)));

            if ($ids !== []) {
                $facts['subscriptions'] = NewsletterSubscription::query()
                    ->whereIn('id', $ids)
                    ->get(['id', 'topics', 'confirmed_at'])
                    ->keyBy('id')
                    ->all();
            }
        }

        return $facts;
    }

    /**
     * O que se sabe de uma pessoa.
     *
     * @param  Person  $person
     * @param  array<string, mixed>  $facts  o de `facts()`
     * @return array{orders: array{count: int, spent: int, last: string|null}, categories: array<int, true>, products: array<int, true>, account: bool, subscription: NewsletterSubscription|null}
     */
    private static function factsOf(array $person, array $facts): array
    {
        $email = $person['email'];

        return [
            'orders' => $facts['orders'][$email] ?? ['count' => 0, 'spent' => 0, 'last' => null],
            'categories' => $facts['categories'][$email] ?? [],
            'products' => $facts['products'][$email] ?? [],
            'account' => isset($facts['accounts'][$email]),
            'subscription' => $person['subscription_id'] === null ? null : ($facts['subscriptions'][$person['subscription_id']] ?? null),
        ];
    }

    /**
     * @param  Rule  $rule
     * @param  array{orders: array{count: int, spent: int, last: string|null}, categories: array<int, true>, products: array<int, true>, account: bool, subscription: NewsletterSubscription|null}  $own
     */
    private static function passes(array $rule, array $own): bool
    {
        $value = $rule['value'];
        $op = $rule['op'] ?? '';

        return match ($rule['field']) {
            self::BOUGHT_CATEGORY => isset($own['categories'][(int) $value]),
            self::NOT_BOUGHT_CATEGORY => ! isset($own['categories'][(int) $value]),
            self::BOUGHT_PRODUCT => isset($own['products'][(int) $value]),
            self::NOT_BOUGHT_PRODUCT => ! isset($own['products'][(int) $value]),
            self::ORDERS_COUNT => $op === 'gte' ? $own['orders']['count'] >= (int) $value : $own['orders']['count'] <= (int) $value,
            self::TOTAL_SPENT => $op === 'gte' ? $own['orders']['spent'] >= (int) $value : $own['orders']['spent'] <= (int) $value,
            self::LAST_ORDER_DAYS => self::inWindow($own['orders']['last'], $op, (int) $value),
            self::HAS_ACCOUNT => $own['account'] === (bool) $value,
            self::SUBSCRIBED_DAYS => self::inWindow($own['subscription']?->confirmed_at?->toDateTimeString(), $op, (int) $value),
            self::TOPIC => $own['subscription']?->accepts((string) $value) === true,
            default => false,
        };
    }

    /**
     * Uma data (`Y-m-d H:i:s`) nos ultimos N dias (`within`) ou ha mais de N
     * dias (`before`). Sem data, nenhuma das duas.
     */
    private static function inWindow(?string $at, string $op, int $days): bool
    {
        if ($at === null) {
            return false;
        }

        $cutoff = now()->subDays($days)->toDateTimeString();

        return $op === 'within' ? $at >= $cutoff : $at < $cutoff;
    }

    /**
     * Os ids dos valores de umas condicoes.
     *
     * @param  list<array<array-key, mixed>>  $rules
     * @param  list<string>  $fields
     * @return list<int>
     */
    private static function ids(array $rules, array $fields): array
    {
        $ids = [];

        foreach ($rules as $rule) {
            if (in_array($rule['field'] ?? null, $fields, true) && is_int($rule['value'] ?? null)) {
                $ids[] = $rule['value'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Os nomes de umas categorias ou produtos, por id (uma consulta).
     *
     * @param  Builder<Category>|Builder<Product>  $query
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private static function names(Builder $query, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $names = [];

        foreach ($query->whereIn('id', $ids)->get() as $model) {
            $names[(int) $model->getKey()] = (string) $model->getAttribute('name');
        }

        return $names;
    }

    /**
     * @param  array<array-key, mixed>  $rule
     * @param  array<int, string>  $categories
     * @param  array<int, string>  $products
     */
    private static function phrase(array $rule, array $categories, array $products): string
    {
        $value = $rule['value'] ?? 0;
        $op = $rule['op'] ?? '';
        $number = (int) (is_scalar($value) ? $value : 0);

        return match ($rule['field'] ?? '') {
            self::BOUGHT_CATEGORY => 'compraram '.($categories[$number] ?? 'uma categoria que já não existe'),
            self::NOT_BOUGHT_CATEGORY => 'não compraram '.($categories[$number] ?? 'uma categoria que já não existe'),
            self::BOUGHT_PRODUCT => 'compraram '.($products[$number] ?? 'um produto que já não existe'),
            self::NOT_BOUGHT_PRODUCT => 'não compraram '.($products[$number] ?? 'um produto que já não existe'),
            self::ORDERS_COUNT => 'fizeram '.($op === 'gte' ? 'pelo menos ' : 'no máximo ').$number.($number === 1 ? ' compra' : ' compras'),
            self::TOTAL_SPENT => 'gastaram '.($op === 'gte' ? 'pelo menos ' : 'no máximo ').self::euros($number),
            self::LAST_ORDER_DAYS => $op === 'within'
                ? 'compraram nos últimos '.self::days($number)
                : 'a última compra foi há mais de '.self::days($number),
            self::HAS_ACCOUNT => $value === true ? 'têm conta' : 'não têm conta',
            self::SUBSCRIBED_DAYS => $op === 'within'
                ? 'subscreveram nos últimos '.self::days($number)
                : 'subscreveram há mais de '.self::days($number),
            self::TOPIC => 'aceitam '.NewsletterTopics::label((string) (is_scalar($value) ? $value : '')),
            default => 'uma condição que já não existe',
        };
    }

    private static function days(int $days): string
    {
        return $days === 1 ? '1 dia' : "{$days} dias";
    }

    /** Cêntimos em euros, "50 €" ou "50,50 €". */
    private static function euros(int $cents): string
    {
        $text = number_format($cents / 100, 2, ',', ' ');

        return (str_ends_with($text, ',00') ? substr($text, 0, -3) : $text).' €';
    }
}
