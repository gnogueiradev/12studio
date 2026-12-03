<?php

namespace App\Http\Middleware;

use App\Models\Conversation;
use App\Services\BrandSettings;
use App\Services\SettingService;
use App\Services\ThemeSettings;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    public function __construct(
        private SettingService $settings,
        private BrandSettings $brand,
        private ThemeSettings $theme,
    ) {}

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            // Nome da loja e frase do rodape, das definicoes. Nada no
            // frontend escreve "12studio" a mao: a mesma instalacao vai
            // servir mais do que uma loja. O logotipo e o do tema (URL
            // relativo, ou null): o BrandSettings::toArray() fica so com o que
            // o formulario da marca edita.
            'brand' => [...$this->brand->toArray(), 'logo' => $this->theme->logoUrl()],
            'auth' => [
                // Campos escolhidos a mao, e nao o modelo inteiro.
                //
                // Isto e partilhado em TODAS as paginas: vai no data-page do
                // HTML inicial e em cada resposta do Inertia. O #[Hidden] do
                // User tapa a password e os segredos do 2FA, mas nao o phone, o
                // nif, o admin_note nem o is_admin — o NIF e dado pessoal, e a
                // nota interna e, por definicao, o que a loja escreve sobre
                // alguem para nao lho mostrar.
                //
                // A lista abaixo e exatamente o que o frontend le (procura por
                // `auth.user` em resources/js). Um campo novo aqui e uma
                // decisao, nao um efeito lateral de acrescentar uma coluna.
                'user' => $this->sharedUser($request),
                // O que o frontend pode mostrar, e nao os papeis em bruto:
                // esconder um link e conforto, quem manda e o servidor.
                'can' => $this->abilities($request),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // Moeda em vigor: o resources/js/lib/money.ts formata por ela em
            // vez do EUR fixo que tinha antes.
            'currency' => $this->settings->currency(),
            // O contador de conversas por ler, na sidebar. So para o
            // backoffice, e so quando a pagina e mesmo renderizada.
            'inbox' => fn (): ?array => $request->user()?->isAdmin()
                ? ['unread' => Conversation::query()->unread()->count()]
                : null,
        ];
    }

    /**
     * @return array{backoffice: bool, production: bool, manageStaff: bool}
     */
    private function abilities(Request $request): array
    {
        $user = $request->user();

        return [
            'backoffice' => $user?->isAdmin() ?? false,
            'production' => $user?->canAccessProduction() ?? false,
            'manageStaff' => $user?->isOwner() ?? false,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sharedUser(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            // Lido pelo settings/profile.tsx para mostrar o aviso de "verifica
            // o teu email".
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
        ];
    }
}
