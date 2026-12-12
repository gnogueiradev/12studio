<?php

namespace App\Http\Controllers\Store\Concerns;

use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * As paginas de entrar e de criar conta: nunca se indexam e nunca mandam
 * Referer (alguns caminhos levam um segredo no URL).
 */
trait PrivateAccountPages
{
    private function private(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /** "ana@exemplo.pt" fica "a***@exemplo.pt". */
    private function mask(string $email): string
    {
        return Str::substr($email, 0, 1).'***@'.Str::after($email, '@');
    }
}
