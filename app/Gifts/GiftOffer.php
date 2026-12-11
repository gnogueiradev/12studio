<?php

namespace App\Gifts;

use App\Models\Variant;
use App\Shop\QuoteLine;

/**
 * O brinde de um carrinho, como o GiftResolver o decidiu a partir da BD.
 * So existe com uma campanha em vigor.
 */
final readonly class GiftOffer
{
    /**
     * @param  int|null  $tierMinCents  o escalao atingido; null se ainda nenhum
     * @param  list<Variant>  $options  as variantes disponiveis desse escalao (com o produto)
     * @param  QuoteLine|null  $line  o brinde escolhido e valido, a 0 €
     * @param  int|null  $nextTierMinCents  o escalao seguinte com algo para dar
     * @param  int  $missingCents  quanto falta para ele (0 sem escalao seguinte)
     * @param  bool  $needsChoice  ha escalao atingido mas falta escolher (ou personalizar)
     */
    public function __construct(
        public int $campaignId,
        public ?int $tierMinCents,
        public array $options,
        public ?QuoteLine $line,
        public ?int $nextTierMinCents,
        public int $missingCents,
        public bool $needsChoice,
    ) {}
}
