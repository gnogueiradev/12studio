<?php

namespace App\Marketing;

use App\Models\PromoCode;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;

/**
 * A chave de uma ficha de contacto no URL. O contacto nao tem id (e uma vista
 * sobre o email) e o email nunca vai num URL: fica nos logs do nginx, no
 * historico do browser e no Referer. A chave e o `Crypt::encryptString` do
 * email normalizado, passado de base64 a base64url (sem `+`, `/` nem `=`).
 *
 * Nao e estavel (o IV muda a cada chamada): dois links para a mesma ficha
 * podem ser diferentes, e os dois abrem.
 */
final class ContactKey
{
    public static function encode(string $email): string
    {
        $normalized = PromoCode::normalizeEmail($email);

        if ($normalized === null) {
            throw new InvalidArgumentException('Um contacto precisa de um email.');
        }

        return rtrim(strtr(Crypt::encryptString($normalized), '+/', '-_'), '=');
    }

    /**
     * O email normalizado por tras da chave. Qualquer falha (base64url
     * invalido, payload adulterado, cifrado com outra chave, ou um valor da
     * app que nao e um email) e um 404.
     */
    public static function decode(string $key): string
    {
        if ($key === '' || preg_match('/^[A-Za-z0-9_-]+$/', $key) !== 1) {
            abort(404);
        }

        $payload = strtr($key, '-_', '+/');
        $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);

        try {
            $email = Crypt::decryptString($payload);
        } catch (DecryptException) {
            abort(404);
        }

        // O `started` dos formularios da montra tambem sai do encryptString:
        // so um email (normalizado, como foi cifrado) abre uma ficha.
        if (! str_contains($email, '@') || PromoCode::normalizeEmail($email) !== $email) {
            abort(404);
        }

        return $email;
    }
}
