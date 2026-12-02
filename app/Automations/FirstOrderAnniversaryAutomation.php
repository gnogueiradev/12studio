<?php

namespace App\Automations;

use App\Customers\CustomerBase;
use App\Email\EmailFamily;
use App\Mail\FirstOrderAnniversaryMail;
use App\Models\AutomationRun;
use App\Models\PromoCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;

/**
 * Aniversario da 1.ª compra: no dia (de Lisboa) em que faz 1, 2, 3... anos da
 * primeira compra paga na montra de um cliente da base, um "obrigado por
 * continuares por aqui" com o botao para a loja. Sem desconto.
 *
 * A primeira compra e a encomenda da montra (`sales_channel = website`) paga,
 * nem cancelada nem reembolsada, mais antiga da pessoa: pela conta ou pelo
 * email (normalizado) da encomenda. O Etsy, o balcao e as outras vendas nao
 * contam. O sujeito e o utilizador e o passo e o numero de anos, por isso cada
 * aniversario sai uma so vez. Quem fez uma compra paga (de qualquer canal) nos
 * ultimos 30 dias ja esta em contacto connosco e fica de fora.
 *
 * Quem nasceu a 29 de fevereiro faz anos a 28 nos anos que nao sao bissextos.
 * O varrimento corre uma vez por dia: um dia sem varrimento perde o email
 * (antes um email perdido do que um repetido).
 */
class FirstOrderAnniversaryAutomation extends Automation
{
    public const KEY = 'first_order_anniversary';

    /** Quem comprou nestes ultimos dias nao recebe o aniversario. */
    private const RECENT_DAYS = 30;

    private const TIMEZONE = 'Europe/Lisbon';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Aniversário da primeira compra';
    }

    public function description(): string
    {
        return 'No dia em que faz um ano (e dois, três...) da primeira compra na loja de um cliente sem ofertas recusadas, um "obrigado por continuares por aqui" com as novidades. Não sai a quem comprou nos últimos 30 dias.';
    }

    public function templateKeys(): array
    {
        return ['first_order_anniversary'];
    }

    /** @return list<AutomationCandidate> */
    public function due(CarbonImmutable $now): array
    {
        $today = $now->setTimezone(self::TIMEZONE);
        $years = [];

        $firsts = DB::table('users')
            ->whereIn('users.id', CustomerBase::users()->select('users.id'))
            ->join('orders', fn (JoinClause $join) => self::samePerson($join, 'orders'))
            ->where('orders.sales_channel', 'website')
            ->where('orders.payment_status', 'paid')
            ->whereNotIn('orders.status', ['cancelled', 'refunded'])
            ->whereNotNull('orders.paid_at')
            // Uma compra da montra de verdade: as do backoffice (mesmo no canal website) nao contam.
            ->whereNull('orders.created_by_user_id')
            ->whereNotExists(fn (QueryBuilder $query) => $this->paidOrders($query)->where('recent.paid_at', '>=', $now->subDays(self::RECENT_DAYS)))
            ->groupBy('users.id')
            // Pre-filtro barato (o varrimento corre de 10 em 10 minutos): o dia de Lisboa de um
            // instante UTC e o dia UTC ou o seguinte. O teste exato e o de PHP, la em baixo.
            ->havingRaw("strftime('%m-%d', min(orders.paid_at)) in (?, ?, ?)", $this->monthDays($today))
            ->selectRaw('users.id as id, min(orders.paid_at) as first_paid_at')
            ->get();

        foreach ($firsts as $row) {
            $first = CarbonImmutable::parse((string) $row->first_paid_at, (string) config('app.timezone'))->setTimezone(self::TIMEZONE);
            $count = $today->year - $first->year;

            // 29 de fevereiro cai a 28 nos anos sem 29 (sem passar a marco).
            if ($count >= 1 && $first->addYearsNoOverflow($count)->format('m-d') === $today->format('m-d')) {
                $years[(int) $row->id] = $count;
            }
        }

        $candidates = [];

        foreach (User::query()->whereKey(array_keys($years))->orderBy('id')->get() as $user) {
            $email = PromoCode::normalizeEmail($user->email);

            if ($email === null) {
                continue;
            }

            $candidates[] = new AutomationCandidate('user', $user->id, $years[$user->id], $email, EmailFamily::CUSTOMER, $now);
        }

        return $candidates;
    }

    /**
     * Nenhuma compra paga depois de a corrida nascer (criada depois, ou paga
     * depois, mesmo que criada antes), e ainda cliente da base.
     */
    public function stillApplies(AutomationRun $run): bool
    {
        $since = $run->created_at ?? now();

        return CustomerBase::users()
            ->whereKey($run->subject_id)
            ->whereNotExists(fn (QueryBuilder $query) => $this->paidOrders($query)
                ->where(fn (QueryBuilder $query) => $query
                    ->where('recent.created_at', '>=', $since)
                    ->orWhere('recent.paid_at', '>=', $since)))
            ->exists();
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        return $this->inLocale(
            new FirstOrderAnniversaryMail(
                User::query()->findOrFail($run->subject_id),
                $run->step,
                WinBackAutomation::shopUrl($locale),
                OptOutLink::requiredFor($run, $locale),
            ),
            $locale,
        );
    }

    /**
     * Os "mes-dia" UTC que podem ser o dia de Lisboa de hoje: hoje, ontem e,
     * a 28 de fevereiro, o 29 (sempre 3, para a consulta ter marcadores fixos).
     *
     * @return list<string>
     */
    private function monthDays(CarbonImmutable $today): array
    {
        $days = [$today->format('m-d'), $today->subDay()->format('m-d'), $today->format('m-d')];

        if ($days[0] === '02-28') {
            $days[2] = '02-29';
        }

        return $days;
    }

    /**
     * As encomendas pagas (de qualquer canal), nem canceladas nem
     * reembolsadas, da pessoa do utilizador da consulta de fora, com o alias
     * `recent`.
     */
    private function paidOrders(QueryBuilder $query): QueryBuilder
    {
        return $query->select(DB::raw(1))
            ->from('orders as recent')
            ->where(fn (QueryBuilder $same) => self::samePerson($same, 'recent'))
            ->where('recent.payment_status', 'paid')
            ->whereNotIn('recent.status', ['cancelled', 'refunded']);
    }

    /** A encomenda `$orders` e da pessoa `users`: pela conta ou pelo email normalizado. */
    private static function samePerson(QueryBuilder $query, string $orders): QueryBuilder
    {
        return $query
            ->whereColumn("{$orders}.user_id", 'users.id')
            // Literais (e nao montados com o alias): o PHPStan so aceita SQL cru literal.
            ->orWhereRaw($orders === 'orders'
                ? 'lower(trim(orders.email)) = lower(trim(users.email))'
                : 'lower(trim(recent.email)) = lower(trim(users.email))');
    }
}
