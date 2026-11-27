<?php

namespace App\Customers;

use App\Models\PromoCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * O browser que pediu o link de entrada (reverificacao de 2026-11-28, login
 * CSRF): quem pedisse um link para o seu email e o mandasse a outra pessoa
 * ("ativa o teu voucher") punha-a dentro da conta dele, e as compras
 * seguintes dela (morada, NIF) iam parar-lhe.
 *
 * Ao pedir, fica um cookie (cifrado e HttpOnly, como todos) com o email. O
 * link entra sozinho nesse browser; noutro, pede-se o email completo, que so
 * quem o pediu sabe.
 */
final class LoginLinkBrowser
{
    public const COOKIE = 'login_link';

    /** Um pouco mais do que vale o link (CustomerLoginLinks::VALID_MINUTES). */
    private const MINUTES = 30;

    public static function remember(string $email): void
    {
        Cookie::queue(Cookie::make(self::COOKIE, (string) PromoCode::normalizeEmail($email), self::MINUTES));
    }

    public static function asked(Request $request, string $email): bool
    {
        $remembered = $request->cookie(self::COOKIE);
        $expected = PromoCode::normalizeEmail($email);

        return is_string($remembered) && $expected !== null && hash_equals($expected, $remembered);
    }

    public static function typed(Request $request, string $email): bool
    {
        $typed = $request->input('email');
        $typed = is_string($typed) ? PromoCode::normalizeEmail($typed) : null;
        $expected = PromoCode::normalizeEmail($email);

        return $typed !== null && $expected !== null && hash_equals($expected, $typed);
    }
}
