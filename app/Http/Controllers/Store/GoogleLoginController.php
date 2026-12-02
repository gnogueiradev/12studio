<?php

namespace App\Http\Controllers\Store;

use App\Customers\GoogleSignIn;
use App\Http\Controllers\Controller;
use App\Models\NewsletterSubscription;
use App\Newsletter\Subscriptions;
use App\Services\StoreSettings;
use App\Support\LocalizedUrl;
use App\Support\SafeReturnPath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Entrar na conta de cliente com o Google (guarda `customer`).
 *
 * O POST guarda na sessao a caixa da newsletter, o idioma e o caminho de
 * volta, e manda para o Google. O Google volta a um so endereco, sem idioma
 * (`/entrar/google/retorno`): o idioma vem da sessao, e o `state` do Socialite
 * protege este passo contra pedidos forjados. Quem decide a conta e o
 * GoogleSignIn. Tudo aqui sai sem indexar e sem Referer.
 */
class GoogleLoginController extends Controller
{
    private const SESSION_KEY = 'google_login';

    public function __construct(
        private GoogleSignIn $google,
        private Subscriptions $newsletter,
        private StoreSettings $store,
    ) {}

    public function redirect(Request $request): Response
    {
        abort_unless(GoogleSignIn::enabled(), 404);

        $data = $request->validate([
            'newsletter' => ['nullable', 'boolean'],
            'voltar' => ['nullable', 'string', 'max:255'],
        ]);

        $request->session()->put(self::SESSION_KEY, [
            // A caixa nunca vem marcada: so conta se a pessoa a marcou.
            'newsletter' => $request->boolean('newsletter'),
            'locale' => app()->getLocale(),
            'return_to' => SafeReturnPath::from($data['voltar'] ?? null),
        ]);

        $target = Socialite::driver('google')->redirect()->getTargetUrl();

        // O formulario e do Inertia: um 302 para fora seguia-se por XHR e
        // parava no CORS. O `location` manda o browser la de verdade.
        return $this->private(Inertia::location($target));
    }

    public function callback(Request $request): Response
    {
        abort_unless(GoogleSignIn::enabled(), 404);

        // Sai da sessao ja, corra bem ou mal: nada disto serve duas vezes.
        $pending = $request->session()->pull(self::SESSION_KEY);
        $pending = is_array($pending) ? $pending : [];
        $locale = $this->locale($pending['locale'] ?? null);
        app()->setLocale($locale);

        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable $exception) {
            // Cancelar no Google, um `state` que nao bate ou o Google em
            // baixo: nada disto e um erro da loja. So a classe, sem dados de
            // quem tentou, e nada chega ao Discord.
            Log::warning('Entrar com o Google falhou.', ['exception' => $exception::class]);

            return $this->refuse($locale);
        }

        $user = $google instanceof AbstractUser
            ? $this->google->resolve(
                (string) $google->getId(),
                (string) $google->getEmail(),
                // O userinfo v3 do Google (o que o Socialite le) diz-o em
                // `email_verified`, um booleano. Qualquer outra coisa recusa.
                ($google->getRaw()['email_verified'] ?? null) === true,
                $google->getName(),
                $locale,
            )
            : null;

        if ($user === null) {
            return $this->refuse($locale);
        }

        Auth::guard('customer')->login($user, remember: true);
        $request->session()->regenerate();

        // O Google provou o email, e a caixa (nunca marcada por omissao) e um
        // consentimento explicito: a inscricao fica logo confirmada.
        if (($pending['newsletter'] ?? false) === true) {
            $this->newsletter->subscribeVerified((string) $user->email, NewsletterSubscription::SOURCE_GOOGLE, $user, locale: $locale);
        }

        // O caminho de volta ja leva o prefixo de idioma de onde a pessoa
        // estava; validado outra vez, por ter passado pela sessao.
        $returnTo = SafeReturnPath::from(is_string($pending['return_to'] ?? null) ? $pending['return_to'] : null);

        return $this->private(redirect($returnTo ?? LocalizedUrl::path('/conta', $locale)));
    }

    /** A mesma mensagem para qualquer falha: nunca diz se o email tem conta. */
    private function refuse(string $locale): Response
    {
        $this->toast(trans('store.account.google_failed'), 'error');

        return $this->private(redirect(LocalizedUrl::path('/entrar', $locale)));
    }

    /** O idioma guardado no POST, se a loja ainda o tiver; senao o de omissao. */
    private function locale(mixed $locale): string
    {
        return is_string($locale) && $this->store->hasLocale($locale)
            ? $locale
            : (string) config('locales.default');
    }

    private function private(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
