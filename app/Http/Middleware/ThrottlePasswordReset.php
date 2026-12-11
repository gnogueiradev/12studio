<?php

namespace App\Http\Middleware;

use App\Support\ClientIp;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limita o pedido e a confirmacao de reposicao de password.
 *
 * O Fortify limita o login, o segundo fator e as passkeys — o config/fortify.php
 * declara um limitador para cada — mas as duas rotas de reposicao ficam so com o
 * middleware `guest`, sem tecto nenhum. Sem isto, um POST em ciclo ao
 * /forgot-password enche a caixa de correio de quem tem conta e queima a quota
 * de envio do SMTP.
 *
 * Hoje o cadeado do EnsureLoginGate tapa-as (quem nao traz o cookie leva 404),
 * mas isso e ocultacao e nao limite: assenta em ninguem conhecer o URL secreto,
 * e cai por completo na Fase 5, quando a loja abrir contas de cliente e as
 * rotas de autenticacao deixarem de estar escondidas.
 *
 * Existe como middleware, e nao como entrada no config/fortify.php, porque o
 * Fortify nao le limitador nenhum para estas duas rotas — regista-as com
 * `guest` e mais nada (ver vendor/laravel/fortify/routes/routes.php).
 */
class ThrottlePasswordReset
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    private const CONFIRM_PER_HOUR = 20;

    /**
     * Por NOME de rota e nao por caminho: o Fortify deixa reconfigurar os URIs
     * (RoutePath::for), e um dia em que /forgot-password passasse a
     * /recuperar-password o limite desaparecia em silencio.
     *
     * @var array<int, string>
     */
    private const LIMITED_ROUTES = ['password.email', 'password.update'];

    public function handle(Request $request, Closure $next): Response
    {
        // A confirmacao de password (o Fortify tambem nao a limita) e a
        // ultima porta antes da equipa, das chaves de API e do consentimento
        // OAuth: com uma sessao roubada, tentava-se sem fim (segunda ronda da
        // revisao de seguranca de 2026-11-27). Por conta e por IP.
        //
        // E 20 por hora so pela conta: por IP, quem rodasse IPs tinha mais 5
        // tentativas por minuto em cada um (2.a ronda de 2026-12-10).
        if ($request->isMethod('POST') && $request->routeIs('password.confirm.store')) {
            $account = 'password-confirm|'.$request->user()?->getAuthIdentifier();

            return $this->throttle($request, fn (Request $request): Response => $this->throttle(
                $request, $next, $account.'|'.ClientIp::key($request),
            ), $account, self::CONFIRM_PER_HOUR, 3600);
        }

        if (! $this->isPasswordReset($request)) {
            return $next($request);
        }

        return $this->throttle($request, $next, $this->throttleKey($request));
    }

    private function throttle(Request $request, Closure $next, string $key, int $max = self::MAX_ATTEMPTS, int $decay = self::DECAY_SECONDS): Response
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new ThrottleRequestsException(
                'Demasiadas tentativas. Tenta daqui a pouco.',
                null,
                ['Retry-After' => RateLimiter::availableIn($key)],
            );
        }

        RateLimiter::hit($key, $decay);

        return $next($request);
    }

    private function isPasswordReset(Request $request): bool
    {
        return $request->isMethod('POST')
            && in_array((string) $request->route()?->getName(), self::LIMITED_ROUTES, true);
    }

    /**
     * Email + IP, o mesmo formato do limitador `login` do
     * FortifyServiceProvider. So por IP, uma unica rede partilhada bloqueava
     * toda a gente; so por email, quem soubesse um endereco bloqueava o dono
     * dele de reaver a conta.
     *
     * O IP so distingue visitantes por causa do trustProxies() do
     * bootstrap/app.php — sem ele todos chegavam com o IP do proxy.
     */
    private function throttleKey(Request $request): string
    {
        // Um email[] em array dava 500 ("Array to string") antes da validacao.
        $email = Str::lower(is_string($value = $request->input(Fortify::email())) ? $value : '');

        return 'password-reset|'.Str::transliterate($email).'|'.ClientIp::key($request);
    }
}
