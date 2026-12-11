<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Responses\FailedPasswordResetLinkRequestResponse;
use App\Http\Responses\LogoutResponse;
use App\Models\User;
use App\Support\ClientIp;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse as FailedPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Hash de comparacao para quem nao pode entrar (ver o authenticateUsing).
     * Feito uma vez por processo com o Hash::make, para ter sempre o custo
     * configurado — o mesmo das passwords da equipa.
     */
    private static ?string $decoyHash = null;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Email desconhecido = link enviado (ver a classe): nao se distingue
        // de um cliente, a quem a recuperacao de password nao envia nada.
        $this->app->singleton(
            FailedPasswordResetLinkRequestResponseContract::class,
            FailedPasswordResetLinkRequestResponse::class,
        );

        // Limpa o historico do Inertia ao sair (ver a classe).
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        // O login normal, mais duas regras: conta desativada pelo dono nao
        // entra, e quem nao e da equipa tambem nao — os compradores da loja
        // tambem sao utilizadores, e por aqui entrariam no backoffice sem
        // segundo fator. A mensagem e a mesma de uma password errada — nao
        // confirma a quem tenta que o email existe. O EnsureAccountUsable
        // apanha o resto (sessoes ja abertas, login por passkey).
        Fortify::authenticateUsing(function (Request $request): ?User {
            $user = User::query()
                ->where(Fortify::username(), $request->input(Fortify::username()))
                ->first();

            $password = (string) $request->input('password');

            // Sempre um bcrypt, mesmo sem conta a verificar (revisao de
            // seguranca de 2026-12-10): sem ele, um email da equipa demorava
            // os ~200 ms do bcrypt e um de cliente ou inexistente respondia
            // logo — o tempo dizia quem era da equipa.
            if ($user === null || $user->isDisabled() || ! $user->isStaff()) {
                Hash::check($password, self::$decoyHash ??= Hash::make(Str::random(40)));

                return null;
            }

            if (! Hash::check($password, $user->password)) {
                return null;
            }

            // Admin cujo unico segundo fator e uma passkey: o Fortify so pede
            // o segundo passo a quem tem codigo da app, por isso a password
            // sozinha abria o backoffice inteiro (2.a ronda de seguranca de
            // 2026-12-10). Esses entram pela passkey; a password recusa com a
            // mesma mensagem de uma password errada.
            if (config('access.staff_two_factor_required')
                && $user->isAdmin()
                && ! $user->hasEnabledTwoFactorAuthentication()
                && $user->passkeys()->exists()) {
                return null;
            }

            return $user;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        // 5 por minuto e 30 por dia por conta: so com o minuto, quem tinha a
        // password podia tentar codigos dias a fio (7200 por dia). Sem
        // login.id na sessao a chave e o IP, em vez de um balde global.
        RateLimiter::for('two-factor', function (Request $request) {
            $id = $request->session()->get('login.id');
            $key = $id === null ? 'ip:'.ClientIp::key($request) : 'user:'.$id;

            return [
                Limit::perMinute(5)->by('2fa:'.$key),
                Limit::perDay(30)->by('2fa:day:'.$key),
            ];
        });

        // Email + IP por minuto, e 20 por hora so pelo email: com muitos IPs,
        // as tentativas contra a mesma conta eram sem fim (segunda ronda da
        // revisao de seguranca de 2026-11-27).
        RateLimiter::for('login', function (Request $request) {
            // Um email[] em array dava 500 antes da validacao (pen testing de 2026-12-09).
            $email = Str::transliterate(Str::lower(is_string($value = $request->input(Fortify::username())) ? $value : ''));

            // O /login esta atras do cadeado (/acesso/<segredo>): um estranho
            // nao chega aqui para gastar as 20 do dono.
            return $email === ''
                ? Limit::perMinute(5)->by('|'.ClientIp::key($request))
                : [
                    Limit::perMinute(5)->by($email.'|'.ClientIp::key($request)),
                    Limit::perHour(20)->by('login:email:'.$email),
                ];
        });

        // Por IP: o credential.id vem do cliente, e um id novo por pedido
        // fazia o limite nunca chegar.
        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by('passkeys:'.ClientIp::key($request));
        });
    }
}
