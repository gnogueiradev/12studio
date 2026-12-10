<?php

namespace App\Customers;

use App\Models\Checkout;
use App\Models\Order;
use App\Models\PromoCode;
use Illuminate\Support\Str;

/**
 * Um codigo de boas-vindas por casa (revisao de seguranca de 2026-12-10,
 * decidido pelo dono). O codigo e um por caixa de correio
 * (IssueWelcomePromoCode), mas com um dominio proprio "catch-all" cada
 * endereco inventado e uma caixa nova, uma conta nova e um codigo novo.
 *
 * Por isso, ao usar um codigo de boas-vindas no "Pagar", confere-se que
 * nenhuma outra compra com um codigo de boas-vindas (paga, por pagar ou com
 * a sessao do Stripe aberta noutro carrinho) foi para a mesma morada de envio
 * OU para o mesmo telemovel, os dois normalizados. Nao e infalivel (uma
 * morada escreve-se de muitas maneiras), mas o telemovel e a morada juntos
 * custam a variar a cada compra. Do lado do custo: dois vizinhos no mesmo
 * predio (mesma rua, porta e codigo postal) ficam com um so codigo.
 */
final class WelcomeHousehold
{
    /**
     * @param  array<string, mixed>  $address  line1, postal_code
     */
    public function alreadyUsed(array $address, ?string $phone, ?int $exceptCartId): bool
    {
        $place = self::place((string) ($address['line1'] ?? ''), (string) ($address['postal_code'] ?? $address['postalCode'] ?? ''));
        $phone = self::phone($phone);

        if ($place === null && $phone === null) {
            return false;
        }

        $same = function (?array $shipping, ?string $otherPhone) use ($place, $phone): bool {
            $otherPlace = is_array($shipping)
                ? self::place((string) ($shipping['line1'] ?? ''), (string) ($shipping['postalCode'] ?? ''))
                : null;

            return ($place !== null && $otherPlace === $place)
                || ($phone !== null && (self::phone($otherPhone) === $phone || self::phone(is_array($shipping) ? ($shipping['phone'] ?? null) : null) === $phone));
        };

        $welcome = PromoCode::query()->where('channel', PromoCode::CHANNEL_WELCOME)->select('id');

        // Em PHP: a morada e o telemovel vivem em JSON e normalizam-se aqui.
        // Sao so as compras feitas com um codigo de boas-vindas.
        $orders = Order::query()
            ->whereIn('promo_code_id', $welcome)
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->get(['phone', 'shipping_address']);

        foreach ($orders as $order) {
            if ($same($order->shipping_address, $order->phone)) {
                return true;
            }
        }

        $open = Checkout::query()
            ->whereIn('promo_code_id', $welcome)
            ->where('status', 'open')
            ->whereNull('order_id')
            ->where('expires_at', '>', now())
            ->when($exceptCartId !== null, fn ($query) => $query->where(
                fn ($query) => $query->whereNull('cart_id')->orWhere('cart_id', '!=', $exceptCartId),
            ))
            ->get(['customer', 'shipping_address']);

        foreach ($open as $checkout) {
            if ($same($checkout->shipping_address, $checkout->customer['phone'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A rua e porta com o codigo postal, so letras e algarismos, sem acentos
     * nem maiusculas: "Rua X, 1" e "rua x 1" sao a mesma casa. O andar
     * (line2) fica de fora: escreve-se de mil maneiras.
     */
    public static function place(string $line1, string $postalCode): ?string
    {
        $street = (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($line1)));
        $postal = (string) preg_replace('/\D/', '', $postalCode);

        return $street === '' || $postal === '' ? null : $postal.'|'.$street;
    }

    /** So os algarismos, sem o indicativo de Portugal. */
    public static function phone(?string $phone): ?string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $phone);

        if (strlen($digits) > 9 && str_starts_with($digits, '00351')) {
            $digits = substr($digits, 5);
        } elseif (strlen($digits) > 9 && str_starts_with($digits, '351')) {
            $digits = substr($digits, 3);
        }

        return $digits === '' ? null : $digits;
    }
}
