<?php

namespace App\Campaigns;

use App\Customers\CustomerBase;
use App\Email\EmailFamily;
use App\Email\Locale\MailLocale;
use App\Email\Suppressions;
use App\Marketing\Purchases;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;

/**
 * Os destinatarios de uma campanha: uma consulta pura, sem escritas, pelo
 * tipo e pelo segmento. Serve a frase do ecra, o MCP e, no inicio do envio,
 * as linhas da caixa de saida. A base, o tema e a supressao voltam a ser
 * perguntados na hora de sair, pelo gate.
 *
 * Tudo se compara pelo email normalizado (`Purchases::emailExpression()`,
 * `lower(trim(email))`); cada email sai uma vez.
 *
 * A populacao de cada tipo (o segmento ja aplicado):
 * - marketing (newsletter, launch, promo): as inscricoes `confirmed`. Os
 *   segmentos olham para as compras validas (`Purchases::validOrders`) pelo
 *   email: `never_bought` = nenhuma; `category` = uma com um item cuja
 *   variante e de um produto da categoria; `inactive_90` = alguma, e a mais
 *   recente paga ha mais de 90 dias. Estao "na base" as que aceitam o tema
 *   do tipo (`NewsletterSubscription::accepts`: sem `topics`, so o mensal).
 * - customers: os compradores, pelo email das compras validas, com os mesmos
 *   filtros `category` e `inactive_90` (em `all`, tambem os emails da
 *   `CustomerBase` cujas compras levaram outro email). Estao "na base" os
 *   emails de `CustomerBase::users()`, que ja deixa de fora a equipa e quem
 *   recusou ofertas.
 * - service (`open_orders`): os emails das encomendas abertas
 *   (`openOrders()`); estao todos "na base".
 *
 * `recipients()` e `estimate()` partem da mesma populacao, por isso nunca
 * discordam. Cada pessoa conta num so balde, por esta ordem:
 * - `skipped.no_base`: no segmento mas fora da base (marketing: sem o tema
 *   do tipo; customers: fora da `CustomerBase`);
 * - `skipped.suppressed`: na base, mas suprimida para a familia do tipo
 *   (`Suppressions::blockedHashes`, a mesma regra do `blocks`);
 * - `recipients`: os restantes, os que `recipients()` devolve.
 *
 * O tema filtra-se em PHP, sobre as inscricoes lidas em lotes por id: e a
 * mesma regra do gate (`accepts`), sem o `json_each` do SQLite, e chega para
 * milhares de linhas. As supressoes leem-se uma vez (os hashes da familia).
 *
 * A lingua da campanha (`CampaignLanguage`) filtra a populacao antes de tudo o
 * resto: so fica quem tem essa lingua (`MailLocale::pick` da lingua da
 * inscricao e, a seguir, da conta com o mesmo email; sem nenhuma, a de
 * omissao). As linguas leem-se em lotes (duas consultas por 500 pessoas), nunca
 * uma a uma. Sem lingua nao se le nada: vai a todos, como sempre.
 *
 * O segmento "a medida" (`CustomSegment`) parte da populacao de `all` do tipo
 * (marketing: inscricoes confirmadas; clientes: a mesma de `all`) e so a
 * filtra, por lotes de 500: a base, o tema e a supressao ficam como estao.
 *
 * Um segmento gravado que deixou de servir (uma categoria apagada, um tipo
 * mudado) da `ValidationException`, nunca cai em silencio para "todos".
 *
 * @phpstan-type Person array{email: string, subscription_id: int|null, in_base: bool}
 */
class CampaignAudience
{
    /** Os estados de uma encomenda paga e ainda por enviar. */
    public const OPEN_ORDER_STATUSES = ['paid', 'in_production', 'ready_to_ship'];

    /** Os canais em que a encomenda e nossa (a Etsy e a Vinted falam pela loja delas). */
    public const OPEN_ORDER_CHANNELS = ['website', 'manual'];

    private const CHUNK = 500;

    public function __construct(private readonly Suppressions $suppressions) {}

    /**
     * Quem recebe: emails normalizados e unicos, com a inscricao nos de
     * marketing (null nos outros). O segmento valida-se ja; a leitura so
     * quando se percorre (e de novo a cada vez).
     *
     * @return LazyCollection<int, array{email: string, subscription_id: int|null}>
     *
     * @throws ValidationException
     */
    public function recipients(Newsletter $newsletter): LazyCollection
    {
        $type = $newsletter->campaignType();
        $segment = CampaignSegment::clean($type, $newsletter->segment);
        $language = CampaignLanguage::of($newsletter);

        return LazyCollection::make(function () use ($type, $segment, $language) {
            $suppressed = $this->suppressions->blockedHashes(CampaignType::family($type));

            foreach ($this->population($type, $segment, $language) as $person) {
                if ($person['in_base'] && ! isset($suppressed[Suppressions::hash($person['email'])])) {
                    yield ['email' => $person['email'], 'subscription_id' => $person['subscription_id']];
                }
            }
        });
    }

    /**
     * Quantos saem e quantos saltam ja agora (ver o docblock da classe).
     *
     * @return array{recipients: int, skipped: array{suppressed: int, no_base: int}}
     *
     * @throws ValidationException
     */
    public function estimate(Newsletter $newsletter): array
    {
        $type = $newsletter->campaignType();
        $segment = CampaignSegment::clean($type, $newsletter->segment);
        $suppressed = $this->suppressions->blockedHashes(CampaignType::family($type));
        $language = CampaignLanguage::of($newsletter);

        $recipients = 0;
        $blocked = 0;
        $noBase = 0;

        foreach ($this->population($type, $segment, $language) as $person) {
            if (! $person['in_base']) {
                $noBase++;
            } elseif (isset($suppressed[Suppressions::hash($person['email'])])) {
                $blocked++;
            } else {
                $recipients++;
            }
        }

        return ['recipients' => $recipients, 'skipped' => ['suppressed' => $blocked, 'no_base' => $noBase]];
    }

    /**
     * A frase do ecra, a partir de um `estimate()`: "Vai para 312 pessoas,
     * sabado, 12 de dezembro, as 10h00; 14 saltam (8 sem base, 6
     * suprimidas)." Com lingua, "Vai para 312 pessoas em ingles, sabado...".
     * Sem hora diz "agora"; sem saltos acaba antes do ponto e virgula. A hora e o dia sao os de Lisboa (`email.timezone`), em
     * portugues. Nunca leva um email.
     *
     * Com um segmento "a medida" (`$segment`), a frase acaba com o que ele
     * pede: "... agora. A medida: compraram Candeeiros e gastaram pelo menos
     * 50 €." Os segmentos prontos nao mudam a frase.
     *
     * @param  array{recipients: int, skipped: array{suppressed: int, no_base: int}}  $estimate
     * @param  array<array-key, mixed>|null  $segment
     */
    public function sentence(array $estimate, ?CarbonImmutable $at, ?string $language = null, ?array $segment = null): string
    {
        $recipients = $estimate['recipients'];
        $noBase = $estimate['skipped']['no_base'];
        $suppressed = $estimate['skipped']['suppressed'];

        $sentence = 'Vai para '.($recipients === 1 ? '1 pessoa' : "{$recipients} pessoas");

        if ($phrase = CampaignLanguage::phrase($language)) {
            $sentence .= ' '.$phrase;
        }

        if ($at === null) {
            $sentence .= ' agora';
        } else {
            $local = $at->setTimezone((string) config('email.timezone'))->settings(['locale' => 'pt']);
            $sentence .= ', '.$local->translatedFormat('l, j \d\e F').', às '.$local->format('H\hi');
        }

        $skipped = $noBase + $suppressed;

        if ($skipped > 0) {
            $parts = array_filter([
                $noBase > 0 ? "{$noBase} sem base" : null,
                $suppressed > 0 ? ($suppressed === 1 ? '1 suprimida' : "{$suppressed} suprimidas") : null,
            ]);

            $sentence .= '; '.($skipped === 1 ? '1 salta' : "{$skipped} saltam").' ('.implode(', ', $parts).')';
        }

        $sentence .= '.';

        $custom = $this->describe($segment);

        return $custom === null ? $sentence : $sentence.' '.$custom.'.';
    }

    /**
     * O que o segmento "a medida" pede, em portugues; null num segmento pronto.
     *
     * @param  array<array-key, mixed>|null  $segment
     */
    public function describe(?array $segment): ?string
    {
        return ($segment['key'] ?? null) === CampaignSegment::CUSTOM ? CustomSegment::describe($segment) : null;
    }

    /**
     * As encomendas abertas do aviso de servico: pagas, ainda por enviar,
     * vendidas por nos (`open_orders`).
     *
     * @return Builder<Order>
     */
    public static function openOrders(): Builder
    {
        return Purchases::validOrders()
            ->whereIn('status', self::OPEN_ORDER_STATUSES)
            ->whereIn('sales_channel', self::OPEN_ORDER_CHANNELS);
    }

    /**
     * O segmento aplicado, cada email uma vez, com a inscricao (so marketing)
     * e se esta na base do tipo.
     *
     * @param  array<array-key, mixed>  $segment
     * @return Generator<int, Person>
     */
    private function population(string $type, array $segment, ?string $language = null): Generator
    {
        $people = $this->everyone($type, $segment);

        return $language === null ? $people : $this->inLanguage($people, $language);
    }

    /**
     * O segmento aplicado, de qualquer lingua.
     *
     * @param  array<array-key, mixed>  $segment
     * @return Generator<int, Person>
     */
    private function everyone(string $type, array $segment): Generator
    {
        $family = CampaignType::family($type);

        // O segmento livre filtra a populacao base do tipo (a de `all`) e
        // nunca a alarga: a base e o tema continuam a ser os do tipo.
        if ($segment['key'] === CampaignSegment::CUSTOM && $family !== EmailFamily::TRANSACTIONAL) {
            $everyone = ['key' => CampaignSegment::ALL];

            yield from CustomSegment::keep(
                $family === EmailFamily::MARKETING
                    ? $this->subscribers((string) CampaignType::topic($type), $everyone)
                    : $this->customers($everyone),
                $segment,
            );

            return;
        }

        if ($family === EmailFamily::MARKETING) {
            yield from $this->subscribers((string) CampaignType::topic($type), $segment);
        } elseif ($family === EmailFamily::CUSTOMER) {
            yield from $this->customers($segment);
        } else {
            foreach ($this->distinctEmails($this->asEmails(self::openOrders())) as $email) {
                yield self::person($email, null, true);
            }
        }
    }

    /**
     * So quem tem esta lingua: a da inscricao e, se faltar ou a loja ja nao a
     * tiver, a da conta com o mesmo email; sem nenhuma, a de omissao (por isso
     * `pt` apanha quem nao tem lingua).
     *
     * A ordem e de proposito a contraria da `MailLocale::forEmail` (a conta
     * primeiro): numa campanha olha-se primeiro para a inscricao, porque e
     * nela que esta o consentimento de marketing e a lingua em que a pessoa
     * o deu; so sem ela, a conta com o mesmo email.
     *
     * @param  Generator<int, Person>  $people
     * @return Generator<int, Person>
     */
    private function inLanguage(Generator $people, string $language): Generator
    {
        foreach (LazyCollection::make(fn () => yield from $people)->chunk(self::CHUNK) as $chunk) {
            $batch = $chunk->values()->all();
            $stored = $this->storedLocales($batch);

            foreach ($batch as $person) {
                $subscription = ($person['subscription_id'] !== null ? ($stored['byId'][$person['subscription_id']] ?? null) : null)
                    ?? ($stored['subscriptions'][$person['email']] ?? null);

                if (MailLocale::pick($subscription, $stored['users'][$person['email']] ?? null) === $language) {
                    yield $person;
                }
            }
        }
    }

    /**
     * As linguas guardadas de um lote, em duas consultas: as inscricoes (por
     * id e por email normalizado) e as contas (por email normalizado). Em cada
     * email fica a mais antiga com lingua. A inscricao tem a prioridade sobre
     * a conta (ver `inLanguage`), ao contrario da `MailLocale::forEmail`.
     *
     * @param  array<int, Person>  $batch
     * @return array{byId: array<int, string>, subscriptions: array<string, string>, users: array<string, string>}
     */
    private function storedLocales(array $batch): array
    {
        $expression = Purchases::emailExpression();
        $emails = array_values(array_unique(array_map(fn (array $person): string => $person['email'], $batch)));
        $byId = [];
        $subscriptions = [];
        $users = [];

        $rows = NewsletterSubscription::query()
            ->whereNotNull('locale')
            ->whereIn(DB::raw($expression), $emails)
            ->orderBy('id')
            ->select(['id', 'locale'])
            ->selectRaw($expression.' as normalized_email')
            ->get();

        foreach ($rows as $row) {
            $locale = (string) $row->getAttribute('locale');
            $byId[$row->id] = $locale;
            $subscriptions[(string) $row->getAttribute('normalized_email')] ??= $locale;
        }

        $accounts = User::query()
            ->whereNotNull('locale')
            ->whereIn(DB::raw($expression), $emails)
            ->orderBy('id')
            ->select(['id', 'locale'])
            ->selectRaw($expression.' as normalized_email')
            ->get();

        foreach ($accounts as $account) {
            $users[(string) $account->getAttribute('normalized_email')] ??= (string) $account->getAttribute('locale');
        }

        return ['byId' => $byId, 'subscriptions' => $subscriptions, 'users' => $users];
    }

    /**
     * As inscricoes confirmadas no segmento; na base as que aceitam o tema.
     * Duas inscricoes com o mesmo email normalizado: fica a mais antiga.
     *
     * @param  array<array-key, mixed>  $segment
     * @return Generator<int, Person>
     */
    private function subscribers(string $topic, array $segment): Generator
    {
        $email = Purchases::emailExpression();

        $query = NewsletterSubscription::query()
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->whereRaw($email." != ''")
            ->select(['id', 'topics'])
            ->selectRaw($email.' as normalized_email');

        match ($segment['key']) {
            CampaignSegment::NEVER_BOUGHT => $query->whereNotIn(DB::raw($email), $this->asEmails(Purchases::validOrders())),
            CampaignSegment::CATEGORY => $query->whereIn(DB::raw($email), $this->categoryBuyers($segment['category_id'] ?? 0)),
            CampaignSegment::INACTIVE_90 => $query->whereIn(DB::raw($email), $this->inactiveBuyers()),
            default => null,
        };

        $seen = [];

        foreach ($query->lazyById(self::CHUNK) as $subscription) {
            $normalized = (string) $subscription->getAttribute('normalized_email');

            if (! isset($seen[$normalized])) {
                $seen[$normalized] = true;

                yield self::person($normalized, $subscription->id, $subscription->accepts($topic));
            }
        }
    }

    /**
     * Os compradores no segmento; na base os emails da `CustomerBase`.
     *
     * @param  array<array-key, mixed>  $segment
     * @return Generator<int, Person>
     */
    private function customers(array $segment): Generator
    {
        $emails = match ($segment['key']) {
            CampaignSegment::CATEGORY => $this->categoryBuyers($segment['category_id'] ?? 0),
            CampaignSegment::INACTIVE_90 => $this->inactiveBuyers(),
            default => $this->asEmails(Purchases::validOrders())->union($this->baseEmails()),
        };

        $base = [];

        foreach ($this->distinctEmails($this->baseEmails()) as $email) {
            $base[$email] = true;
        }

        foreach ($this->distinctEmails($emails) as $email) {
            yield self::person($email, null, isset($base[$email]));
        }
    }

    /**
     * @return Person
     */
    private static function person(string $email, ?int $subscriptionId, bool $inBase): array
    {
        return ['email' => $email, 'subscription_id' => $subscriptionId, 'in_base' => $inBase];
    }

    /**
     * Os emails da base de clientes, normalizados, como `email`.
     */
    private function baseEmails(): QueryBuilder
    {
        return CustomerBase::users()
            ->whereNotNull('users.email')
            ->selectRaw('lower(trim(users.email)) as email')
            ->toBase();
    }

    /**
     * Quem tem uma compra valida com um item de um produto desta categoria.
     */
    private function categoryBuyers(int $categoryId): QueryBuilder
    {
        return $this->asEmails(Purchases::validOrders()
            ->whereExists(fn (QueryBuilder $items) => $items->select(DB::raw(1))
                ->from('order_items')
                ->join('variants', 'variants.id', '=', 'order_items.variant_id')
                ->join('products', 'products.id', '=', 'variants.product_id')
                ->whereColumn('order_items.order_id', 'orders.id')
                ->where('products.category_id', $categoryId)));
    }

    /**
     * Quem comprou, mas a compra valida mais recente foi paga ha mais de
     * `INACTIVE_DAYS` dias. Uma encomenda paga sem `paid_at` conta pela data
     * de criacao: ignora-la fazia de um cliente recente um inativo.
     */
    private function inactiveBuyers(): QueryBuilder
    {
        $email = Purchases::emailExpression();
        $cutoff = now()->subDays(CampaignSegment::INACTIVE_DAYS)->toDateTimeString();

        return $this->asEmails(Purchases::validOrders())
            ->groupByRaw($email)
            ->havingRaw('max(coalesce(paid_at, created_at)) < ?', [$cutoff]);
    }

    /**
     * Uma consulta de encomendas reduzida ao email normalizado, como `email`.
     *
     * @param  Builder<Order>  $orders
     */
    private function asEmails(Builder $orders): QueryBuilder
    {
        return $orders->selectRaw(Purchases::emailExpression().' as email')->toBase();
    }

    /**
     * Os emails (a coluna `email`) de uma consulta, sem vazios nem
     * repetidos, lidos em lotes.
     *
     * @return LazyCollection<int, string>
     */
    private function distinctEmails(QueryBuilder $emails): LazyCollection
    {
        return DB::query()
            ->fromSub($emails, 'segment')
            ->where('segment.email', '!=', '')
            ->select('segment.email')
            ->distinct()
            ->orderBy('segment.email')
            ->lazy(self::CHUNK)
            ->map(fn (object $row): string => (string) data_get($row, 'email'));
    }
}
