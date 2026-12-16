<?php

namespace App\Customers;

use App\Models\User;
use App\Shop\CartCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * A sessao de cliente (guarda `customer`) presa a palavra-passe com que
 * entrou. Mudada a palavra-passe noutro sitio (o "Esqueci-me", a conta), as
 * outras sessoes saem na pagina seguinte, em qualquer pagina da loja e nao so
 * em /conta: o `AuthenticateSession` do Laravel so olha para a guarda por
 * omissao (a `web`, da equipa), e so em /conta escrevia a marca: quem entrasse
 * e ficasse no carrinho nunca a tinha (revisao de seguranca de 2026-12-12).
 */
class CustomerSession
{
    private const KEY = 'customer_password_mark';

    /**
     * Entra, muda o id da sessao e marca-a com a palavra-passe de agora. Sem
     * carrinho com artigos neste browser, volta o ultimo da conta.
     */
    public static function start(Request $request, User $user, bool $remember): void
    {
        Auth::guard('customer')->login($user, $remember);
        $request->session()->regenerate();
        self::mark($request, $user);
        CartCookie::restore($request, $user);
    }

    /** Depois de mudar a palavra-passe nesta sessao: esta continua. */
    public static function mark(Request $request, User $user): void
    {
        $request->session()->put(self::KEY, self::fingerprint($user));
    }

    /**
     * A sessao ainda serve? Com a marca de uma palavra-passe antiga, nao.
     * Sem marca (uma sessao de antes desta versao, ou que voltou pelo cookie
     * "manter a sessao", cujo `remember_token` roda a cada palavra-passe
     * nova), marca-se com a de agora e segue: todas as entradas pela loja
     * (palavra-passe, link, registo, Google) ja a deixam marcada.
     */
    public static function isCurrent(Request $request, User $user): bool
    {
        $mark = $request->session()->get(self::KEY);

        if (! is_string($mark)) {
            self::mark($request, $user);

            return true;
        }

        return hash_equals(self::fingerprint($user), $mark);
    }

    /** Nunca o hash da palavra-passe em si na sessao: um HMAC dele. */
    private static function fingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key'));
    }
}
