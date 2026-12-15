<?php

namespace App\Customers;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Quantas fichas de cliente nasceram hoje, este mes e no total. "Hoje" e
 * "este mes" contam-se em Lisboa (`email.timezone`), como as datas que o
 * backoffice mostra: com a app em UTC, uma conta criada as 00:30 de Lisboa
 * contava-se no dia anterior.
 *
 * Conta fichas (`users`, nunca a equipa), com ou sem conta na loja: o mesmo
 * universo do "Total" dos Clientes.
 */
final class NewCustomers
{
    /** @return array{today: int, month: int, total: int} */
    public static function counts(?CarbonImmutable $now = null): array
    {
        $local = ($now ?? CarbonImmutable::now())->setTimezone((string) config('email.timezone'));
        $appTimezone = (string) config('app.timezone');

        $since = fn (CarbonImmutable $start): int => User::query()->customers()
            ->where('created_at', '>=', $start->setTimezone($appTimezone))
            ->count();

        return [
            'today' => $since($local->startOfDay()),
            'month' => $since($local->startOfMonth()),
            'total' => User::query()->customers()->count(),
        ];
    }
}
