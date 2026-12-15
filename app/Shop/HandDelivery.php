<?php

namespace App\Shop;

use App\Services\StoreSettings;
use Illuminate\Support\Facades\Auth;

/**
 * A entrega em mao em Gaia: gratis, para quem tem uma morada nos codigos
 * postais que o dono escolheu nas Definicoes. So existe com a montra a vender
 * a quem pede (o mesmo criterio do carrinho: ShopGate).
 */
final class HandDelivery
{
    public function __construct(
        private StoreSettings $store,
        private ShopGate $gate,
    ) {}

    public function available(): bool
    {
        return $this->store->handDelivery()['enabled']
            && $this->gate->allows(Auth::guard('web')->user());
    }

    /**
     * Um codigo de 4 digitos cobre todas as moradas com esse prefixo; um de 7
     * so a si proprio.
     */
    public function covers(string $postalCode): bool
    {
        $postalCode = trim($postalCode);

        foreach ($this->postalCodes() as $code) {
            if ($postalCode === $code || (strlen($code) === 4 && str_starts_with($postalCode, $code.'-'))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function postalCodes(): array
    {
        return $this->store->handDelivery()['postal_codes'];
    }
}
