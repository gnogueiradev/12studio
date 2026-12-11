<?php

namespace App\Http\Middleware;

use App\Alerts\SecurityAlerts;
use App\Models\User;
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

    /**
     * Tecto por conta, de qualquer IP, para a confirmacao de password.
     */
    private const CONFIRM_MAX_PER_USER = 20;

    private const CONFIRM_USER_DECAY_SECONDS = 3600;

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
        // E 20 por hora so pela conta, com alerta: por IP, quem rodasse IPs
        // tinha mais 5 tentativas por minuto em cada um (2026-12-10).
        if ($request->isMethod('POST') && $request->routeIs('password.confirm.store')) {
            $this->throttleConfirmationPerUser($request);

            return $this->throttle($request, $next, 'password-confirm|'.$request->user()?->getAuthIdentifier().'|'.ClientIp::key($request));
        }

        if (! $this->isPasswordReset($request)) {
            return $next($request);
        }

        return $this->throttle($request, $next, $this->throttleKey($request));
    }

    /**
     * So por conta e por hora (revisao de seguranca de 2026-12-10): o limite
     * por conta + IP dava 5 tentativas por minuto a cada IP novo, e quem
     * tem uma sessao roubada e uma rede de proxies rodava de IP sem fim. Ao
     * chegar ao tecto, um alerta no #seguranca — uma pessoa nao confirma a
     * password 20 vezes numa hora.
     */
    private function throttleConfirmationPerUser(Request $request): void
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return;
        }

        $key = 'password-confirm-user|'.$user->getAuthIdentifier();

        if (RateLimiter::tooManyAttempts($key, self::CONFIRM_MAX_PER_USER)) {
            throw new ThrottleRequestsException(
                'Demasiadas tentativas. Tenta daqui a pouco.',
                null,
                ['Retry-After' => RateLimiter::availableIn($key)],
            );
        }

        // So a primeira vez que chega ao tecto: as seguintes ja nao passam
        // do tooManyAttempts acima.
        if (RateLimiter::hit($key, self::CONFIRM_USER_DECAY_SECONDS) === self::CONFIRM_MAX_PER_USER) {
            app(SecurityAlerts::class)->passwordConfirmLimit($user);
        }
    }

    private function throttle(Request $request, Closure $next, string $key): Response
    {
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw new ThrottleRequestsException(
                'Demasiadas tentativas. Tenta daqui a pouco.',
                null,
                ['Retry-After' => RateLimiter::availableIn($key)],
            );
        }

        RateLimiter::hit($key, self::DECAY_SECONDS);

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
