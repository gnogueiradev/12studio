<?php

namespace App\Customers;

use Carbon\CarbonImmutable;

/**
 * Uma linha da lista de pessoas (`People`): um cliente com ficha, um inscrito
 * na newsletter ou quem comprou sem conta, uma so vez. Os totais contam so as
 * encomendas validas (`Purchases::validOrdersAllowingNoEmail`), cada uma uma
 * vez.
 */
final readonly class PersonRow
{
    /**
     * @param  string  $key  o email normalizado, ou `#<userId>` para um cliente sem email
     * @param  int|null  $userId  a ficha (`users`); para um email, a mais antiga com esse email
     * @param  string|null  $name  o da ficha; sem ficha (ou com o nome tirado do email), o da encomenda valida mais recente
     * @param  'account'|'record'|'bought'|'newsletter'  $origin  tem conta na loja; senao so ficha; senao comprou; senao so a newsletter
     * @param  bool  $subscribed  inscricao na newsletter `confirmed`
     * @param  bool  $inCustomerBase  na base do "cliente" (`CustomerBase`)
     * @param  string|null  $suppression  o motivo mais forte da supressao, se houver
     * @param  string|null  $customerType  `particular` ou `empresa`; null sem ficha
     * @param  list<string>  $tags  os nomes das etiquetas da ficha
     * @param  CarbonImmutable|null  $createdAt  quando a ficha nasceu (`users.created_at`); null sem ficha
     */
    public function __construct(
        public string $key,
        public ?int $userId,
        public ?string $email,
        public ?string $name,
        public string $origin,
        public bool $subscribed,
        public bool $inCustomerBase,
        public ?string $suppression,
        public ?string $customerType,
        public array $tags,
        public int $ordersCount,
        public int $totalCents,
        public ?CarbonImmutable $lastOrderAt,
        public ?CarbonImmutable $createdAt = null,
    ) {}
}
