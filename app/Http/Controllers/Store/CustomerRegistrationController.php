<?php

namespace App\Http\Controllers\Store;

use App\Customers\CustomerRegistrations;
use App\Customers\CustomerSession;
use App\Customers\GoogleSignIn;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Store\Concerns\PrivateAccountPages;
use App\Models\NewsletterSubscription;
use App\Newsletter\Subscriptions;
use App\Store\Seo;
use App\Support\LocalizedUrl;
use App\Support\SafeReturnPath;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Criar conta na montra (CustomerRegistrations): o formulario, o link de
 * confirmacao que chega por email e o "reenviar". A conta so funciona depois
 * de confirmada, e a confirmacao pede a palavra-passe escolhida.
 */
class CustomerRegistrationController extends Controller
{
    use PrivateAccountPages;

    public function __construct(
        private CustomerRegistrations $registrations,
        private Subscriptions $newsletter,
    ) {}

    public function show(Request $request): Response
    {
        $voltar = $request->query('voltar');

        return $this->private(Inertia::render('store/account/register', [
            'returnTo' => SafeReturnPath::from(is_string($voltar) ? $voltar : null),
            'googleEnabled' => GoogleSignIn::enabled(),
            // Depois do POST a pagina mostra "vai ao teu email".
            'sent' => (bool) $request->session()->get('customer_registration_sent', false),
        ])
            ->withViewData(['seo' => Seo::make(path: '/criar-conta', title: trans('store.account.register_title'), index: false)])
            ->toResponse($request));
    }

    /** Responde sempre o mesmo, haja conta com esse email ou nao. */
    public function store(Request $request): Response
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'max:255', 'confirmed', Password::defaults()],
            // Nunca marcada por omissao: e um consentimento, e so vale depois
            // de o email se confirmar.
            'newsletter' => ['nullable', 'boolean'],
            'voltar' => ['nullable', 'string', 'max:255'],
        ], [], [
            'name' => trans('store.attributes.name'),
            'email' => trans('store.attributes.email'),
            'password' => trans('store.attributes.password'),
        ]);

        $this->registrations->register(
            $data['name'],
            $data['email'],
            $data['password'],
            (bool) ($data['newsletter'] ?? false),
            $data['voltar'] ?? null,
            app()->getLocale(),
        );

        $request->session()->flash('customer_registration_sent', true);

        return $this->private(redirect(LocalizedUrl::path('/criar-conta')));
    }

    /** O link do email: mostra para que email e, sem o gastar. */
    public function confirm(Request $request, string $token): Response
    {
        $email = $this->registrations->pendingEmail($token);

        return $this->private(Inertia::render('store/account/activate', [
            'token' => $token,
            'email' => $email === null ? null : $this->mask($email),
        ])->withViewData(['seo' => Seo::make(path: '/criar-conta', title: trans('store.account.activate_title'), index: false)])
            ->toResponse($request));
    }

    public function activate(Request $request, string $token): Response
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'max:255'],
        ], [], [
            'password' => trans('store.attributes.password'),
        ]);

        $result = $this->registrations->confirm($token, $data['password'], app()->getLocale());

        if ($result === null) {
            // Link ainda valido: foi a palavra-passe. O link nao se gasta.
            if ($this->registrations->pendingEmail($token) !== null) {
                return $this->private(redirect(LocalizedUrl::path('/criar-conta/'.$token))
                    ->withErrors(['password' => trans('store.account.activate_password_wrong')]));
            }

            $this->toast(trans('store.account.activate_invalid'), 'error');

            return $this->private(redirect(LocalizedUrl::path('/entrar')));
        }

        $user = $result['user'];

        // Sem "manter a sessao": o link pode ter sido aberto num computador
        // que nao e da pessoa. Quem quiser, marca-o na proxima entrada.
        CustomerSession::start($request, $user, remember: false);

        // O email ficou provado agora, e a caixa (nunca marcada por omissao)
        // foi um consentimento explicito no registo.
        if ($result['newsletter']) {
            $this->newsletter->subscribeVerified((string) $user->email, NewsletterSubscription::SOURCE_REGISTRATION, $user, locale: app()->getLocale());
        }

        $this->toast(trans('store.account.activated'));

        return $this->private(redirect($result['returnTo'] ?? LocalizedUrl::path('/conta')));
    }

    /** "Reenviar o email de confirmacao". Responde sempre o mesmo. */
    public function resend(Request $request): Response
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
        ], [], [
            'email' => trans('store.attributes.email'),
        ]);

        $this->registrations->resend($data['email'], app()->getLocale());
        $this->toast(trans('store.account.resent'));

        return $this->private(redirect(LocalizedUrl::path('/entrar')));
    }
}
