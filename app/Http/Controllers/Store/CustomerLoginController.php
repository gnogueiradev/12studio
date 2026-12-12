<?php

namespace App\Http\Controllers\Store;

use App\Customers\CustomerDirectory;
use App\Customers\CustomerLoginLinks;
use App\Customers\CustomerRegistrations;
use App\Customers\CustomerSession;
use App\Customers\DecoyHash;
use App\Customers\GoogleSignIn;
use App\Customers\LoginLinkBrowser;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Store\Concerns\PrivateAccountPages;
use App\Models\User;
use App\Store\Seo;
use App\Support\LocalizedUrl;
use App\Support\SafeReturnPath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Entrar na conta de cliente (guarda `customer`) com email e palavra-passe, e
 * o "Esqueci-me da palavra-passe": um link no email que leva a uma pagina onde
 * se escolhe uma nova (CustomerLoginLinks). Contas novas: CustomerRegistrationController.
 *
 * O GET do link so mostra a pagina: os leitores de email e os antivirus abrem
 * os links sozinhos, e um GET que fizesse alguma coisa gastava o link antes do
 * cliente. Tudo aqui sai sem indexar e sem Referer.
 */
class CustomerLoginController extends Controller
{
    use PrivateAccountPages;

    public function __construct(
        private CustomerLoginLinks $links,
        private CustomerDirectory $directory,
        private CustomerRegistrations $registrations,
    ) {}

    public function show(Request $request): Response
    {
        // `?voltar=` so passa se for um caminho da loja; a pagina devolve-o
        // no POST, e quem decide outra vez e o `login`.
        $voltar = $request->query('voltar');
        $returnTo = SafeReturnPath::from(is_string($voltar) ? $voltar : null);

        return $this->private(Inertia::render('store/account/login', [
            'returnTo' => $returnTo,
            // Sem as chaves do Google, a pagina fica so com a palavra-passe.
            'googleEnabled' => GoogleSignIn::enabled(),
            // A palavra-passe estava certa, mas o registo ainda nao foi
            // confirmado: a pagina oferece reenviar o email.
            'unconfirmed' => (bool) $request->session()->get('customer_unconfirmed', false),
        ])
            ->withViewData(['seo' => Seo::make(path: '/entrar', title: trans('store.account.login_title'), index: false)])
            ->toResponse($request));
    }

    /**
     * A mensagem de erro e sempre a mesma, haja conta ou nao. So quem escreve
     * a palavra-passe de um registo por confirmar fica a saber que falta
     * confirmar o email.
     */
    public function login(Request $request): Response
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'remember' => ['nullable', 'boolean'],
            'voltar' => ['nullable', 'string', 'max:255'],
        ], [], [
            'email' => trans('store.attributes.email'),
            'password' => trans('store.attributes.password'),
        ]);

        $returnTo = SafeReturnPath::from($data['voltar'] ?? null);
        $user = $this->directory->loginOwner($data['email']);

        $usable = $user instanceof User && $user->email_verified_at !== null;

        // Sempre um, e um so, bcrypt: sem conta, com uma conta-sombra (quem
        // comprou sem conta) ou com a equipa, contra um hash de engodo. O
        // tempo de resposta nao diz que emails compraram na loja (revisao de
        // seguranca de 2026-12-12).
        $matches = Hash::check($data['password'], $usable ? (string) $user->password : DecoyHash::value());

        if (! $usable || ! $matches) {
            $unconfirmed = $this->registrations->awaitsConfirmation($data['email'], $data['password']);

            if ($unconfirmed) {
                $request->session()->flash('customer_unconfirmed', true);
            }

            return $this->private(redirect($this->loginPath($returnTo))
                ->withErrors(['email' => trans($unconfirmed ? 'store.account.not_confirmed' : 'store.account.login_failed')]));
        }

        CustomerSession::start($request, $user, remember: (bool) ($data['remember'] ?? false));

        // O caminho de volta ja leva o prefixo de idioma de onde a pessoa
        // estava: vai como esta. Sem ele, a conta.
        return $this->private(redirect($returnTo ?? LocalizedUrl::path('/conta')));
    }

    /** "Esqueci-me da palavra-passe": so o campo do email. */
    public function forgot(Request $request): Response
    {
        $voltar = $request->query('voltar');

        return $this->private(Inertia::render('store/account/forgot', [
            'returnTo' => SafeReturnPath::from(is_string($voltar) ? $voltar : null),
        ])
            ->withViewData(['seo' => Seo::make(path: '/entrar/recuperar', title: trans('store.account.forgot_title'), index: false)])
            ->toResponse($request));
    }

    /** Responde sempre o mesmo, haja conta com esse email ou nao. */
    public function send(Request $request): Response
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'voltar' => ['nullable', 'string', 'max:255'],
        ], [], [
            'email' => trans('store.attributes.email'),
        ]);

        $this->links->send($data['email'], $data['voltar'] ?? null, app()->getLocale());
        LoginLinkBrowser::remember($data['email']);
        $this->toast(trans('store.account.sent'));

        // Caminho fixo e nao `back()`: a pagina nao manda Referer, e o
        // Referer nao decide para onde a loja manda o cliente.
        return $this->private(redirect(LocalizedUrl::path('/entrar/recuperar')));
    }

    /** Mostra para que email e o link, sem o gastar; o formulario faz o POST. */
    public function confirm(Request $request, string $token): Response
    {
        $email = $this->links->pendingEmail($token);

        // O caminho do SEO (canonical, hreflang) fica sem o segredo.
        return $this->private(Inertia::render('store/account/confirm', [
            'token' => $token,
            'email' => $email === null ? null : $this->mask($email),
            // Aberto noutro browser que nao o que pediu: pede-se o email.
            'needsEmail' => $email !== null && ! LoginLinkBrowser::asked($request, $email),
        ])->withViewData(['seo' => Seo::make(path: '/entrar/recuperar', title: trans('store.account.reset_title'), index: false)])
            ->toResponse($request));
    }

    public function enter(Request $request, string $token): Response
    {
        $data = $request->validate([
            'email' => ['nullable', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255', 'confirmed', Password::defaults()],
        ], [], [
            'password' => trans('store.attributes.password'),
        ]);

        // Noutro browser so entra quem escreve o email para onde o link foi:
        // um link mandado por outra pessoa nao a pode por dentro da conta
        // dela. Errado, o link nao se gasta.
        $pending = $this->links->pendingEmail($token);

        if ($pending !== null && ! LoginLinkBrowser::asked($request, $pending) && ! LoginLinkBrowser::typed($request, $pending)) {
            return $this->private(redirect(LocalizedUrl::path('/entrar/'.$token))
                ->withErrors(['email' => trans('store.account.confirm_email_wrong')]));
        }

        // Antes de `enter`, que gasta o link e com ele o caminho de volta.
        $returnTo = $this->links->pendingReturnPath($token);
        $user = $this->links->enter($token, $data['password'], app()->getLocale());

        if ($user === null) {
            $this->toast(trans('store.account.link_invalid'), 'error');

            return $this->private(redirect(LocalizedUrl::path('/entrar/recuperar')));
        }

        // Sem "manter a sessao": o link pode ter sido aberto num computador
        // que nao e da pessoa. Quem quiser, marca-o na proxima entrada.
        CustomerSession::start($request, $user, remember: false);
        $this->toast(trans('store.account.password_saved'));

        return $this->private(redirect($returnTo ?? LocalizedUrl::path('/conta')));
    }

    /**
     * Sai so da guarda `customer`. Sem invalidate(): a sessao e a mesma da
     * equipa (guarda `web`) e do carrinho, e quem testa uma conta de cliente
     * no browser do backoffice continua dentro do backoffice.
     */
    public function logout(Request $request): Response
    {
        Auth::guard('customer')->logout();
        $request->session()->regenerateToken();
        // As paginas da conta (moradas, encomendas) ficavam no historico do
        // browser: o "voltar" num computador partilhado mostrava-as depois
        // de sair (revisao de seguranca de 2026-12-10).
        Inertia::clearHistory();

        return $this->private(redirect(LocalizedUrl::path('/')));
    }

    private function loginPath(?string $returnTo): string
    {
        return LocalizedUrl::path('/entrar').($returnTo === null ? '' : '?voltar='.rawurlencode($returnTo));
    }
}
