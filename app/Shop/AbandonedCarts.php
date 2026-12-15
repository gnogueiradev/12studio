<?php

namespace App\Shop;

use App\Automations\AbandonedCartAutomation;
use App\Automations\AbandonedPaymentAutomation;
use App\Automations\Automations;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A regra dos carrinhos abandonados, so de leitura: que compras deixadas a
 * meio contam como abandonadas, quais ainda decorrem e quais a pessoa acabou
 * por concluir. As linhas montam-se em PHP sobre, no maximo, `LIMIT`
 * candidatos de cada fonte; as recuperacoes e os lembretes carregam-se em
 * lote (uma consulta de cada), nunca por linha.
 *
 * - checkouts: `open`, sem encomenda e com `customer` (o `expired` quer dizer
 *   substituido, nunca abandono); de cada email fica o mais recente; a sessao
 *   dentro do prazo e "a decorrer";
 * - carrinhos: de um cliente com sessao (nunca a equipa), com linhas, sem
 *   checkout depois da ultima mudanca, o mais recente
 *   de cada cliente, e so se o dono nao tem um checkout candidato; mexido
 *   ha menos de `IDLE_MINUTES` e "a decorrer" (ao vivo), depois abandonado;
 * - carrinhos de visitantes (sem sessao de cliente ao mexer-lhes): a mesma
 *   regra; sem email aparecem mas nao se contactam nem se recuperam; com o
 *   email do passo 1 do checkout trazem o estado do consentimento
 *   (`AbandonedRow::$consent`);
 * - recuperado: uma encomenda paga (ou a espera do Multibanco) do mesmo email
 *   ou cliente, nos `RECOVERY_DAYS` a seguir ao inicio.
 */
final class AbandonedCarts
{
    public const TABS = ['abandoned', 'running', 'recovered'];

    public const PERIODS = [7, 30, 60];

    public const IDLE_MINUTES = 60;

    public const RECOVERY_DAYS = 7;

    public const LIMIT = 2000;

    /**
     * Os tres separadores e o resumo de uma so vez: os candidatos calculam-se
     * uma vez (e cada carrinho cota-se uma vez) e tudo o resto sai deles. E o
     * que a pagina usa; `rows` e `summary` sao atalhos para uma parte.
     *
     * @return array{abandoned: Collection<int, AbandonedRow>, running: Collection<int, AbandonedRow>, recovered: Collection<int, AbandonedRow>, summary: array{abandonedCount: int, abandonedCents: int, recoveredCount: int, recoveredCents: int, anonymousCount: int}}
     */
    public static function snapshot(int $days, CarbonImmutable $now): array
    {
        // Lido uma vez por pedido, para os candidatos e para as corridas.
        $enabled = self::reminderSwitches();
        $candidates = self::candidates($days, $now, $enabled);

        $abandoned = self::newestFirst($candidates
            ->filter(fn (AbandonedRow $row): bool => ! self::isRunning($row, $now) && $row->recovery === null));
        $running = self::newestFirst($candidates
            ->filter(fn (AbandonedRow $row): bool => self::isRunning($row, $now) && $row->recovery === null));
        $recovered = self::newestFirst(self::recovered($candidates, $days, $now, $enabled));

        return [
            'abandoned' => $abandoned,
            'running' => $running,
            'recovered' => $recovered,
            'summary' => self::summarize($abandoned, $recovered, $days, $now),
        ];
    }

    /**
     * As linhas de um separador (um separador desconhecido le-se como
     * `abandoned`).
     *
     * @return Collection<int, AbandonedRow>
     */
    public static function rows(string $tab, int $days, CarbonImmutable $now): Collection
    {
        $snapshot = self::snapshot($days, $now);

        return match ($tab) {
            'running' => $snapshot['running'],
            'recovered' => $snapshot['recovered'],
            default => $snapshot['abandoned'],
        };
    }

    /**
     * @return array{abandonedCount: int, abandonedCents: int, recoveredCount: int, recoveredCents: int, anonymousCount: int}
     */
    public static function summary(int $days, CarbonImmutable $now): array
    {
        return self::snapshot($days, $now)['summary'];
    }

    /**
     * @param  Collection<int, AbandonedRow>  $rows
     * @return Collection<int, AbandonedRow>
     */
    private static function newestFirst(Collection $rows): Collection
    {
        return $rows
            ->sort(fn (AbandonedRow $a, AbandonedRow $b): int => [$b->startedAt->getTimestamp(), $b->id] <=> [$a->startedAt->getTimestamp(), $a->id])
            ->values();
    }

    /**
     * @param  Collection<int, AbandonedRow>  $abandoned
     * @param  Collection<int, AbandonedRow>  $recovered
     * @return array{abandonedCount: int, abandonedCents: int, recoveredCount: int, recoveredCents: int, anonymousCount: int}
     */
    private static function summarize(Collection $abandoned, Collection $recovered, int $days, CarbonImmutable $now): array
    {
        return [
            'abandonedCount' => $abandoned->count(),
            'abandonedCents' => (int) $abandoned->sum(fn (AbandonedRow $row): int => $row->valueCents ?? 0),
            'recoveredCount' => $recovered->count(),
            'recoveredCents' => (int) $recovered->sum(fn (AbandonedRow $row): int => $row->recovery['totalCents'] ?? 0),
            // Os visitantes sem conta ja estao nas linhas; isto so conta os que nao deram email.
            'anonymousCount' => $abandoned->filter(fn (AbandonedRow $row): bool => $row->source === 'cart' && $row->userId === null && $row->email === null)->count(),
        ];
    }

    /**
     * A decorrer: um checkout com a sessao de pagamento aberta, ou um carrinho
     * mexido ha menos de `IDLE_MINUTES` (ao vivo: a pessoa ainda esta a
     * escolher). Parado esse tempo, o carrinho passa a abandonado.
     */
    private static function isRunning(AbandonedRow $row, CarbonImmutable $now): bool
    {
        if ($row->source === 'cart') {
            return $row->recovery === null && $row->startedAt->greaterThan($now->subMinutes(self::IDLE_MINUTES));
        }

        return $row->expiresAt !== null && $row->expiresAt->greaterThan($now);
    }

    /**
     * Os checkouts e os carrinhos candidatos, com recuperacao e lembrete.
     *
     * @param  array{checkout: bool, cart: bool}  $enabled
     * @return Collection<int, AbandonedRow>
     */
    private static function candidates(int $days, CarbonImmutable $now, array $enabled): Collection
    {
        $since = $now->subDays($days);
        $staff = self::staffEmails();

        $checkouts = self::latestCheckouts($since, $staff);
        $carts = self::latestCarts($since, $checkouts)->concat(self::anonymousCarts($since, $checkouts, $staff));

        $reminders = self::reminders($checkouts, $carts);

        /** @var list<array{source: string, model: Checkout|Cart, email: ?string, userId: ?int, startedAt: CarbonImmutable}> $subjects */
        $subjects = [];
        foreach ($checkouts as $email => $checkout) {
            $subjects[] = ['source' => 'checkout', 'model' => $checkout, 'email' => (string) $email, 'userId' => $checkout->user_id, 'startedAt' => CarbonImmutable::make($checkout->created_at) ?? $now];
        }
        foreach ($carts as $cart) {
            $subjects[] = ['source' => 'cart', 'model' => $cart, 'email' => self::cartEmailOf($cart), 'userId' => $cart->user_id, 'startedAt' => CarbonImmutable::make($cart->updated_at) ?? $now];
        }

        $recoveries = self::recoveriesFor(
            array_map(fn (array $s): array => ['email' => $s['email'], 'userId' => $s['userId'], 'startedAt' => $s['startedAt'], 'runId' => $reminders[$s['source'].':'.$s['model']->id]['runId'] ?? null], $subjects),
        );

        $rows = [];
        $quoter = app(CartQuoter::class);
        foreach ($subjects as $i => $s) {
            $model = $s['model'];
            $recovery = $recoveries[$i];
            // Sem email nao ha lembrete possivel: dizer "ainda nao" enganava.
            $reminder = $s['email'] === null
                ? ['status' => 'unreachable', 'at' => null, 'reason' => null]
                : self::reminderOf($reminders[$s['source'].':'.$model->id] ?? null, $s['source'], $enabled);

            if ($model instanceof Checkout) {
                $lines = [];
                foreach ((array) $model->items_snapshot as $line) {
                    $lines[] = [
                        'name' => (string) ($line['product_name'] ?? ''),
                        'variant' => isset($line['variant_label']) ? (string) $line['variant_label'] : null,
                        'qty' => (int) ($line['qty'] ?? 1),
                        'lineCents' => (int) ($line['line_total_cents'] ?? 0),
                    ];
                }

                $rows[] = new AbandonedRow(
                    source: 'checkout',
                    id: $model->id,
                    startedAt: $s['startedAt'],
                    email: $s['email'],
                    name: self::nameOf($model),
                    userId: $model->user_id,
                    lines: $lines,
                    valueCents: $lines === [] ? null : $model->total_cents,
                    valueIsToday: false,
                    promoCode: $model->promo_code,
                    multibanco: (bool) $model->multibanco,
                    paymentFailed: $model->payment_failed_at !== null,
                    reminder: $reminder,
                    recovery: $recovery,
                    expiresAt: CarbonImmutable::make($model->expires_at),
                );

                continue;
            }

            $cartEmail = app(CartEmail::class);
            $lines = [];
            $value = null;
            // Um carrinho recuperado ja nao tem linhas que valha a pena cotar.
            if ($recovery === null) {
                $quote = $quoter->quote($model, $s['email']);
                foreach ($quote->lines as $line) {
                    $lines[] = ['name' => $line->productName, 'variant' => $line->variantLabel, 'qty' => $line->qty, 'lineCents' => $line->lineCents];
                }
                $value = $lines === [] ? null : $quote->totalCents;
            }

            $rows[] = new AbandonedRow(
                source: 'cart',
                id: $model->id,
                startedAt: $s['startedAt'],
                email: $s['email'],
                name: $model->user?->name,
                userId: $model->user_id,
                lines: $recovery === null ? $lines : [],
                valueCents: $value,
                valueIsToday: true,
                promoCode: $model->promo_code,
                multibanco: false,
                paymentFailed: false,
                reminder: $reminder,
                recovery: $recovery,
                expiresAt: null,
                consent: self::consentOf($model, $cartEmail),
            );
        }

        return collect($rows);
    }

    /**
     * Os candidatos com recuperacao, mais as corridas do carrinho abandonado
     * do periodo cuja pessoa comprou (sem linhas: o carrinho esvaziou-se).
     *
     * @param  Collection<int, AbandonedRow>  $candidates
     * @param  array{checkout: bool, cart: bool}  $enabled
     * @return Collection<int, AbandonedRow>
     */
    private static function recovered(Collection $candidates, int $days, CarbonImmutable $now, array $enabled): Collection
    {
        $rows = $candidates->filter(fn (AbandonedRow $row): bool => $row->recovery !== null)->values();
        $seen = array_fill_keys($rows->pluck('email')->filter()->all(), true);
        $staff = self::staffEmails();

        $runs = AutomationRun::query()
            ->where('automation', AbandonedCartAutomation::KEY)
            ->where('subject_type', 'cart')
            ->where('created_at', '>=', $now->subDays($days))
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->filter(fn (AutomationRun $run): bool => ! isset($staff[PromoCode::normalizeEmail($run->email)]))
            ->values();

        $carts = Cart::query()->with('user')->whereIn('id', $runs->pluck('subject_id'))->get()->keyBy('id');

        $subjects = [];
        foreach ($runs as $run) {
            $subjects[] = [
                'email' => PromoCode::normalizeEmail($run->email),
                'userId' => $carts->get($run->subject_id)?->user_id,
                'startedAt' => CarbonImmutable::make($run->created_at) ?? $now,
                'runId' => $run->id,
            ];
        }

        $recoveries = self::recoveriesFor($subjects);
        $reminders = self::indexRuns($runs->load('outboundEmail'));

        foreach ($runs as $i => $run) {
            $email = $subjects[$i]['email'];
            // Um email nulo nao junta corridas: cada uma conta por si.
            if ($recoveries[$i] === null || ($email !== null && isset($seen[$email]))) {
                continue;
            }

            if ($email !== null) {
                $seen[$email] = true;
            }
            $cart = $carts->get($run->subject_id);

            $rows->push(new AbandonedRow(
                source: 'cart',
                id: $run->subject_id,
                startedAt: $subjects[$i]['startedAt'],
                email: $email,
                name: $cart?->user?->name,
                userId: $subjects[$i]['userId'],
                lines: [],
                valueCents: null,
                valueIsToday: true,
                promoCode: null,
                multibanco: false,
                paymentFailed: false,
                reminder: self::reminderOf($reminders['cart:'.$run->subject_id] ?? null, 'cart', $enabled),
                recovery: $recoveries[$i],
                expiresAt: null,
            ));
        }

        return $rows;
    }

    /**
     * O checkout aberto mais recente de cada email (nunca da equipa): so os
     * abertos se tiram uns aos outros, como na automacao do pagamento.
     *
     * @param  array<string, true>  $staff
     * @return array<string, Checkout> pelo email normalizado
     */
    private static function latestCheckouts(CarbonImmutable $since, array $staff): array
    {
        $found = [];

        $open = Checkout::query()
            ->where('status', 'open')
            ->whereNull('order_id')
            ->whereNotNull('customer')
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        foreach ($open as $checkout) {
            $email = self::emailOf($checkout);

            if ($email !== null && ! isset($staff[$email]) && ! isset($found[$email])) {
                $found[$email] = $checkout;
            }
        }

        return $found;
    }

    /**
     * @param  array<string, Checkout>  $checkouts
     * @return Collection<int, Cart>
     */
    private static function latestCarts(CarbonImmutable $since, array $checkouts): Collection
    {
        $owners = [];
        foreach ($checkouts as $checkout) {
            if ($checkout->user_id !== null) {
                $owners[$checkout->user_id] = true;
            }
        }

        $seen = [];

        return Cart::query()
            ->whereNotNull('user_id')
            ->whereHas('user', fn (Builder $query) => $query->scopes('customers'))
            ->whereHas('items')
            ->where('updated_at', '>=', $since)
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('checkouts')
                ->whereColumn('checkouts.cart_id', 'carts.id')
                ->whereColumn('checkouts.created_at', '>=', 'carts.updated_at'))
            ->with('user')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->filter(function (Cart $cart) use (&$seen, $checkouts, $owners): bool {
                if (isset($seen[$cart->user_id])) {
                    return false;
                }
                $seen[$cart->user_id] = true;

                $email = self::emailOf($cart->user);

                return ! isset($owners[$cart->user_id]) && ($email === null || ! isset($checkouts[$email]));
            })
            ->values();
    }

    /**
     * Os carrinhos de quem nao tinha sessao de cliente quando lhes mexeu: sem
     * dono, cada um e um browser. Com linhas e sem checkout depois da ultima
     * mudanca (esse ja conta como checkout); a decorrer ou abandonados pela
     * mesma regra dos outros carrinhos. Quem deu o email no passo 1 do checkout
     * traz-o (`carts.email`) e o estado da caixa do lembrete; a equipa nunca
     * conta e um email que ja tem checkout aberto aparece so como checkout.
     * Sem email nunca recebem lembrete nem se sabe se compraram.
     *
     * @param  array<string, Checkout>  $checkouts
     * @param  array<string, true>  $staff
     * @return Collection<int, Cart>
     */
    private static function anonymousCarts(CarbonImmutable $since, array $checkouts, array $staff): Collection
    {
        $skip = array_keys($checkouts + $staff);

        return Cart::query()
            ->whereNull('user_id')
            ->whereHas('items')
            ->where('updated_at', '>=', $since)
            ->when($skip !== [], fn (Builder $query) => $query
                ->where(fn (Builder $q) => $q->whereNull('email')->orWhereNotIn('email', $skip)))
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('checkouts')
                ->whereColumn('checkouts.cart_id', 'carts.id')
                ->whereColumn('checkouts.created_at', '>=', 'carts.updated_at'))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * O email de uma linha de carrinho: o da conta; sem conta, o que o
     * visitante deu no passo 1 do checkout.
     */
    private static function cartEmailOf(Cart $cart): ?string
    {
        if ($cart->user_id !== null) {
            return self::emailOf($cart->user);
        }

        return is_string($cart->email) && trim($cart->email) !== '' ? PromoCode::normalizeEmail($cart->email) : null;
    }

    /**
     * O estado da caixa do lembrete deste carrinho: `granted` (consentimento
     * em vigor), `refused` (recusou), `none` (deu o email e nao decidiu);
     * null sem email no carrinho.
     *
     * @return 'granted'|'none'|'refused'|null
     */
    private static function consentOf(Cart $cart, CartEmail $cartEmail): ?string
    {
        $email = is_string($cart->email) ? PromoCode::normalizeEmail($cart->email) : null;

        if ($email === null) {
            return null;
        }

        if ($cartEmail->consentFor($cart, $email) !== null) {
            return 'granted';
        }

        return $cartEmail->refused($cart, $email) ? 'refused' : 'none';
    }

    /**
     * As corridas dos lembretes, de uma vez, com o email da caixa de saida.
     *
     * @param  array<string, Checkout>  $checkouts
     * @param  Collection<int, Cart>  $carts
     * @return array<string, array{run: AutomationRun, runId: int}> por `checkout:id` ou `cart:id`
     */
    private static function reminders(array $checkouts, Collection $carts): array
    {
        $checkoutIds = array_map(fn (Checkout $checkout): int => $checkout->id, array_values($checkouts));
        $cartIds = $carts->pluck('id')->all();

        if ($checkoutIds === [] && $cartIds === []) {
            return [];
        }

        return self::indexRuns(AutomationRun::query()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $q) => $q->where('automation', AbandonedPaymentAutomation::KEY)
                    ->where('subject_type', 'checkout')->whereIn('subject_id', $checkoutIds))
                ->orWhere(fn (Builder $q) => $q->where('automation', AbandonedCartAutomation::KEY)
                    ->where('subject_type', 'cart')->whereIn('subject_id', $cartIds)))
            ->orderBy('id')
            ->with('outboundEmail')
            ->get());
    }

    /**
     * @param  Collection<int, AutomationRun>  $runs
     * @return array<string, array{run: AutomationRun, runId: int}> a corrida mais recente de cada sujeito
     */
    private static function indexRuns(Collection $runs): array
    {
        $byKey = [];
        foreach ($runs->sortBy('id') as $run) {
            $byKey[$run->subject_type.':'.$run->subject_id] = ['run' => $run, 'runId' => $run->id];
        }

        return $byKey;
    }

    /**
     * Se as duas automacoes dos lembretes estao ligadas, lido uma vez por `snapshot`.
     *
     * @return array{checkout: bool, cart: bool}
     */
    private static function reminderSwitches(): array
    {
        $automations = app(Automations::class);

        return [
            'checkout' => $automations->enabled(AbandonedPaymentAutomation::KEY),
            'cart' => $automations->enabled(AbandonedCartAutomation::KEY),
        ];
    }

    /**
     * @param  array{run: AutomationRun, runId: int}|null  $found
     * @param  array{checkout: bool, cart: bool}  $enabled
     * @return array{status: 'sent'|'queued'|'skipped'|'none'|'off', at: ?CarbonImmutable, reason: ?string}
     */
    private static function reminderOf(?array $found, string $source, array $enabled): array
    {
        if ($found === null) {
            return ['status' => $enabled[$source] ? 'none' : 'off', 'at' => null, 'reason' => null];
        }

        $email = $found['run']->outboundEmail;

        if ($email === null) {
            return ['status' => 'skipped', 'at' => null, 'reason' => $found['run']->skip_reason];
        }

        return match ($email->status) {
            OutboundEmail::STATUS_SENT => ['status' => 'sent', 'at' => CarbonImmutable::make($email->sent_at), 'reason' => null],
            OutboundEmail::STATUS_QUEUED, OutboundEmail::STATUS_SENDING => ['status' => 'queued', 'at' => CarbonImmutable::make($email->next_attempt_at), 'reason' => null],
            default => ['status' => 'skipped', 'at' => null, 'reason' => $email->skip_reason ?? $found['run']->skip_reason],
        };
    }

    /**
     * A primeira encomenda valida (ou a espera do Multibanco) de cada
     * pessoa, nos `RECOVERY_DAYS` a seguir ao inicio, numa so consulta.
     *
     * @param  list<array{email: ?string, userId: ?int, startedAt: CarbonImmutable, runId: ?int}>  $subjects
     * @return list<array{orderId: int, orderNumber: string, at: CarbonImmutable, totalCents: int, pending: bool, byEmail: bool}|null> pela ordem dos sujeitos
     */
    private static function recoveriesFor(array $subjects): array
    {
        if ($subjects === []) {
            return [];
        }

        $emails = array_values(array_unique(array_filter(array_column($subjects, 'email'))));
        $userIds = array_values(array_unique(array_filter(array_column($subjects, 'userId'))));
        $from = min(array_map(fn (array $s): int => $s['startedAt']->getTimestamp(), $subjects));
        $to = max(array_map(fn (array $s): int => $s['startedAt']->getTimestamp(), $subjects)) + self::RECOVERY_DAYS * 86400;

        // Sem `Purchases::validOrders()`: este exige email, e uma encomenda
        // manual de um cliente sem email conta pelo `user_id`.
        $orders = Order::query()
            ->where('created_at', '>=', CarbonImmutable::createFromTimestamp($from))
            ->where('created_at', '<=', CarbonImmutable::createFromTimestamp($to))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $q) => $q->where('payment_status', 'paid')->whereNotIn('status', ['cancelled', 'refunded']))
                ->orWhere('status', 'pending_payment'))
            ->where(function (Builder $query) use ($emails, $userIds): void {
                $query->whereIn(DB::raw('lower(trim(email))'), $emails);
                if ($userIds !== []) {
                    $query->orWhereIn('user_id', $userIds);
                }
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $result = [];
        foreach ($subjects as $s) {
            $end = $s['startedAt']->addDays(self::RECOVERY_DAYS);

            $order = $orders->first(function (Order $order) use ($s, $end): bool {
                $at = CarbonImmutable::make($order->created_at);
                $sameEmail = $s['email'] !== null && $order->email !== null && PromoCode::normalizeEmail($order->email) === $s['email'];
                $sameUser = $s['userId'] !== null && $order->user_id === $s['userId'];

                return $at !== null && $at->greaterThanOrEqualTo($s['startedAt']) && $at->lessThanOrEqualTo($end) && ($sameEmail || $sameUser);
            });

            $result[] = $order === null ? null : [
                'orderId' => $order->id,
                'orderNumber' => $order->order_number,
                'at' => CarbonImmutable::make($order->created_at) ?? $s['startedAt'],
                'totalCents' => $order->total_cents,
                'pending' => $order->status === 'pending_payment' && $order->payment_status !== 'paid',
                'byEmail' => $s['runId'] !== null
                    && $order->attribution_source_type === 'automation'
                    && $order->attribution_source_id === $s['runId'],
            ];
        }

        return $result;
    }

    /**
     * Os emails da equipa, normalizados: nunca entram nas listas.
     *
     * @return array<string, true>
     */
    private static function staffEmails(): array
    {
        $emails = [];

        foreach (User::query()->staff()->whereNotNull('email')->pluck('email') as $email) {
            $emails[PromoCode::normalizeEmail($email)] = true;
        }

        return $emails;
    }

    private static function emailOf(Checkout|User|null $subject): ?string
    {
        $email = $subject instanceof Checkout ? ($subject->customer['email'] ?? null) : $subject?->email;

        return is_string($email) && trim($email) !== '' ? PromoCode::normalizeEmail($email) : null;
    }

    private static function nameOf(Checkout $checkout): ?string
    {
        $name = $checkout->customer['name'] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }
}
