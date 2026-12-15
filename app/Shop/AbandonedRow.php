<?php

namespace App\Shop;

use Carbon\CarbonImmutable;

/**
 * Uma linha da pagina dos carrinhos abandonados: uma compra deixada a meio
 * (um checkout ou um carrinho), com o lembrete que lhe coube e a encomenda que
 * a recuperou, se houve. Montada por `AbandonedCarts`.
 */
final readonly class AbandonedRow
{
    /**
     * @param  'checkout'|'cart'  $source
     * @param  list<array{name: string, variant: ?string, qty: int, lineCents: int}>  $lines
     * @param  array{status: 'sent'|'queued'|'skipped'|'none'|'off'|'unreachable', at: ?CarbonImmutable, reason: ?string}  $reminder
     * @param  array{orderId: int, orderNumber: string, at: CarbonImmutable, totalCents: int, pending: bool, byEmail: bool}|null  $recovery
     * @param  'granted'|'none'|'refused'|null  $consent  o lembrete do carrinho com email (a caixa do passo 1); null sem email no carrinho
     */
    public function __construct(
        public string $source,
        public int $id,
        public CarbonImmutable $startedAt,
        public ?string $email,
        public ?string $name,
        public ?int $userId,
        public array $lines,
        public ?int $valueCents,
        public bool $valueIsToday,
        public ?string $promoCode,
        public bool $multibanco,
        public bool $paymentFailed,
        public array $reminder,
        public ?array $recovery,
        public ?CarbonImmutable $expiresAt,
        public ?string $consent = null,
    ) {}
}
