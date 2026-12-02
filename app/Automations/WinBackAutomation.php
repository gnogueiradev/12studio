<?php

namespace App\Automations;

use App\Customers\CustomerBase;
use App\Email\EmailFamily;
use App\Mail\WinBackMail;
use App\Models\AutomationRun;
use App\Models\PromoCode;
use App\Models\User;
use App\Support\LocalizedUrl;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;

/**
 * Saudades: a um cliente da base cuja ultima compra paga (nem cancelada nem
 * reembolsada) foi ha entre 120 e 365 dias, um "ha novidades" com o botao
 * para a loja. Sem desconto.
 *
 * O sujeito e o utilizador e o passo e o ano de Lisboa. Uma por pessoa a
 * cada 365 dias: o `due` deixa de fora quem ja tem uma corrida (enviada ou
 * saltada) nos ultimos 365 dias, e o indice unico das corridas continua a
 * guardar o mesmo ano. O limite dos 365 dias da compra impede que ligar a
 * automacao escreva a quem ja nao compra ha anos.
 */
class WinBackAutomation extends Automation
{
    public const KEY = 'win_back';

    /** A janela, em dias desde a ultima compra paga. */
    private const FROM_DAYS = 120;

    private const UNTIL_DAYS = 365;

    /** Uma corrida por pessoa neste numero de dias. */
    private const ONCE_EVERY_DAYS = 365;

    private const TIMEZONE = 'Europe/Lisbon';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Saudades';
    }

    public function description(): string
    {
        return 'Um "há novidades na loja" a quem comprou na loja sem recusar ofertas e não volta a comprar há entre 120 e 365 dias. No máximo um a cada 365 dias a cada pessoa.';
    }

    public function templateKeys(): array
    {
        return ['win_back'];
    }

    /** @return list<AutomationCandidate> */
    public function due(CarbonImmutable $now): array
    {
        $from = $now->subDays(self::UNTIL_DAYS);
        $until = $now->subDays(self::FROM_DAYS);
        $step = $now->setTimezone(self::TIMEZONE)->year;
        $candidates = [];

        $users = CustomerBase::users()
            ->whereExists(fn (QueryBuilder $query) => $this->paidOrders($query)->whereBetween('orders.created_at', [$from, $until]))
            ->whereNotExists(fn (QueryBuilder $query) => $this->paidOrders($query)->where('orders.created_at', '>', $until))
            ->whereNotExists(fn (QueryBuilder $query) => $query->select(DB::raw(1))
                ->from('automation_runs')
                ->where('automation_runs.automation', self::KEY)
                ->where('automation_runs.subject_type', 'user')
                ->whereColumn('automation_runs.subject_id', 'users.id')
                ->where('automation_runs.created_at', '>=', $now->subDays(self::ONCE_EVERY_DAYS)))
            ->orderBy('users.id')
            ->get();

        foreach ($users as $user) {
            $email = PromoCode::normalizeEmail($user->email);

            if ($email === null) {
                continue;
            }

            $candidates[] = new AutomationCandidate('user', $user->id, $step, $email, EmailFamily::CUSTOMER, $now);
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
                    ->where('orders.created_at', '>=', $since)
                    ->orWhere('orders.paid_at', '>=', $since)))
            ->exists();
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        return $this->inLocale(
            new WinBackMail(User::query()->findOrFail($run->subject_id), self::shopUrl($locale), OptOutLink::requiredFor($run, $locale)),
            $locale,
        );
    }

    /**
     * A pagina inicial da montra, com o host do `APP_URL`: sem lingua (ou na
     * de omissao), na rota sem idioma; noutra, com o prefixo (`/en`).
     */
    public static function shopUrl(?string $locale = null): string
    {
        return rtrim((string) config('app.url'), '/')
            .LocalizedUrl::path(route('home', absolute: false), $locale ?? (string) config('locales.default'));
    }

    /** As encomendas pagas, nem canceladas nem reembolsadas, do utilizador da consulta de fora. */
    private function paidOrders(QueryBuilder $query): QueryBuilder
    {
        return $query->select(DB::raw(1))
            ->from('orders')
            ->whereColumn('orders.user_id', 'users.id')
            ->where('orders.payment_status', 'paid')
            ->whereNotIn('orders.status', ['cancelled', 'refunded']);
    }
}
