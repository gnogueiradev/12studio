<?php

namespace App\Automations;

use App\Customers\CustomerBase;
use App\Email\EmailFamily;
use App\Mail\WinBackMail;
use App\Models\AutomationRun;
use App\Models\PromoCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;

/**
 * Saudades: a um cliente da base cuja ultima compra paga (nem cancelada nem
 * reembolsada) foi ha entre 120 e 365 dias, um "ha novidades" com o botao
 * para a loja. Sem desconto.
 *
 * O sujeito e o utilizador e o passo e o ano de Lisboa: uma por pessoa e por
 * ano, pelo indice unico das corridas. O limite dos 365 dias impede que
 * ligar a automacao escreva a quem ja nao compra ha anos.
 */
class WinBackAutomation extends Automation
{
    public const KEY = 'win_back';

    /** A janela, em dias desde a ultima compra paga. */
    private const FROM_DAYS = 120;

    private const UNTIL_DAYS = 365;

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
        return 'Um "há novidades na loja" a quem comprou na loja sem recusar ofertas e não volta a comprar há entre 120 e 365 dias. No máximo um por ano a cada pessoa.';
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

    /** Nenhuma compra paga depois de a corrida nascer, e ainda cliente da base. */
    public function stillApplies(AutomationRun $run): bool
    {
        $since = $run->created_at ?? now();

        return CustomerBase::users()
            ->whereKey($run->subject_id)
            ->whereNotExists(fn (QueryBuilder $query) => $this->paidOrders($query)->where('orders.created_at', '>=', $since))
            ->exists();
    }

    public function mail(AutomationRun $run): Mailable
    {
        return new WinBackMail(User::query()->findOrFail($run->subject_id), self::shopUrl(), OptOutLink::requiredFor($run));
    }

    /** A pagina inicial da montra, na rota sem idioma, com o host do `APP_URL`. */
    public static function shopUrl(): string
    {
        return rtrim((string) config('app.url'), '/').route('home', absolute: false);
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
