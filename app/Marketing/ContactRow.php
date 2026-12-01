<?php

namespace App\Marketing;

use Carbon\CarbonImmutable;

/**
 * Uma linha da lista de contactos: uma pessoa pelo email normalizado. Os
 * totais contam so as encomendas pagas, nem canceladas nem reembolsadas.
 */
final readonly class ContactRow
{
    /**
     * @param  string|null  $name  o da conta; sem conta, o da encomenda paga mais recente
     * @param  bool  $subscribed  inscricao na newsletter `confirmed`
     * @param  bool  $inCustomerBase  na base do "cliente" (`App\Customers\CustomerBase`)
     * @param  string|null  $suppression  o motivo mais forte da supressao, se houver
     */
    public function __construct(
        public string $email,
        public ?string $name,
        public bool $subscribed,
        public bool $inCustomerBase,
        public ?string $suppression,
        public int $ordersCount,
        public int $totalCents,
        public ?CarbonImmutable $lastOrderAt,
    ) {}
}
