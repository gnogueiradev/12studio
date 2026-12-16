<?php

namespace App\Http\Middleware;

use App\Customers\CustomerSession;
use App\Models\User;
use App\Shop\CartCookie;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Em todos os pedidos web: uma sessao de cliente cuja palavra-passe mudou
 * noutro sitio sai antes de a pagina a usar (o carrinho, a compra, a conta).
 * So a guarda `customer`, e sem invalidate(): a sessao e a mesma do
 * backoffice e do carrinho. Sem cliente na sessao nao faz nada.
 */
class EndStaleCustomerSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession()) {
            $guard = Auth::guard('customer');
            $user = $guard->user();

            if ($user instanceof User && ! CustomerSession::isCurrent($request, $user)) {
                $guard->logout();
                CartCookie::forget($request);
            }
        }

        return $next($request);
    }
}
