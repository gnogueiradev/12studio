<?php

namespace App\Providers;

use App\Alerts\AuthEventSubscriber;
use App\Alerts\SystemAlerts;
use App\Email\Listeners\GuardDirectMail;
use App\Email\Listeners\RecordDirectMail;
use App\Mcp\CurrentToken;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\EmailAppearance;
use App\Services\SettingService;
use App\Store\StoreErrorPage;
use App\Support\ClientIp;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Markdown;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\Scope;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // `scoped` e nao `singleton`: a cache de definicoes do SettingService
        // e por pedido. Num worker de filas, cada job arranca com a tabela
        // relida em vez de arrastar valores de horas antes.
        $this->app->scoped(SettingService::class);

        // O aspeto dos emails: uma so instancia por pedido (ou job), para a
        // pre-visualizacao (`trying`) chegar ao tema e as seccoes ao mesmo tempo.
        $this->app->scoped(EmailAppearance::class);

        // As rotas do Passport NAO se registam sozinhas: o routes/ai.php
        // regista a mao so as quatro que o OAuth do claude.ai precisa, cada
        // uma com o seu porteiro. As outras — o JSON API de clientes e de
        // personal access tokens, o device flow — seriam atalhos a volta da
        // pagina de chaves (sem confirmar a password). Tem de ser no register: o
        // Passport regista as rotas no boot dele, que corre antes deste.
        Passport::ignoreRoutes();
        Passport::$deviceCodeGrantEnabled = false;
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Os emails em markdown levam texto de clientes (o nome numa
        // conversa): sem isto, "[Clica aqui](https://...)" virava um link
        // num email assinado pela loja.
        Markdown::withSecuredEncoding();

        $this->configureDefaults();
        $this->configurePasswordResetLinks();
        $this->configurePassport();
        $this->configureRateLimiting();
        $this->configureAlerts();
        $this->configureDirectMail();

        // Os erros da montra (404, 500) com o layout dela; o resto fica igual.
        Inertia::handleExceptionsUsing(fn (ExceptionResponse $response) => app(StoreErrorPage::class)($response));
    }

    /**
     * Alertas do Discord que nao nascem num servico nosso: os eventos de
     * autenticacao do Laravel, do Fortify e das passkeys, os jobs que
     * esgotam as tentativas e o batimento do scheduler (visto a cada /up).
     */
    protected function configureAlerts(): void
    {
        Event::subscribe(AuthEventSubscriber::class);

        Queue::failing(fn (JobFailed $event) => app(SystemAlerts::class)->jobFailed($event));

        Event::listen(DiagnosingHealth::class, fn () => app(SystemAlerts::class)->checkHeartbeat());
    }

    /**
     * Os emails que nao passam pela caixa de saida: a supressao cancela-os na
     * hora de sair e cada envio fica em `outbound_emails`. A mao, porque o
     * auto-discovery so ve `app/Listeners`.
     */
    protected function configureDirectMail(): void
    {
        Event::listen(MessageSending::class, GuardDirectMail::class);
        Event::listen(MessageSent::class, RecordDirectMail::class);
    }

    /**
     * Passport serve so o MCP: chaves de API (personal access tokens) e, na
     * fase do claude.ai, OAuth. Dois scopes e mais nada.
     */
    protected function configurePassport(): void
    {
        Passport::tokensCan([
            ApiKeyService::SCOPE_READ => 'Ver produtos, stock, catálogo e encomendas',
            ApiKeyService::SCOPE_WRITE => 'Criar e alterar produtos, preços, stock, catálogo e encomendas',
        ]);

        // Tetos do JWT. O OAuth fica curto. A chave pessoal pode nao ter
        // validade, por isso o JWT dela dura 100 anos; a validade escolhida
        // (7/30/90 dias) vive no expires_at da linha e e o EnsureMcpToken que
        // a aplica. Revogar continua a matar qualquer uma na hora.
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));
        Passport::personalAccessTokensExpireIn(CarbonInterval::years(100));

        // Um cliente OAuth que nao peca scope nenhum leva so leitura — nunca
        // escrita por omissao.
        Passport::defaultScopes([ApiKeyService::SCOPE_READ]);

        Passport::authorizationView(fn (array $parameters) => $this->consentPage($parameters));
    }

    /**
     * O ecra "O Claude quer acesso ao 12studio". O destaque vai para o dominio
     * para onde o acesso e entregue (o redirect), e nao para o nome do cliente
     * — esse escolhe-o quem se registou.
     *
     * @param  array<string, mixed>  $parameters  Os que o AuthorizationController do Passport passa.
     */
    private function consentPage(array $parameters): Response
    {
        /** @var Client $client */
        $client = $parameters['client'];
        /** @var Request $request */
        $request = $parameters['request'];
        /** @var User $user */
        $user = $parameters['user'];
        /** @var array<int, Scope> $scopes */
        $scopes = $parameters['scopes'];

        $redirect = (string) ($request->query('redirect_uri') ?: ($client->redirect_uris[0] ?? ''));

        return Inertia::render('auth/oauth-authorize', [
            'clientName' => $client->name,
            'redirectHost' => parse_url($redirect, PHP_URL_HOST) ?: $redirect,
            'scopes' => collect($scopes)
                ->map(fn (Scope $scope): array => ['id' => $scope->id, 'description' => $scope->description])
                ->values()
                ->all(),
            'canWrite' => collect($scopes)->contains(fn (Scope $scope): bool => $scope->id === ApiKeyService::SCOPE_WRITE),
            'authToken' => (string) $parameters['authToken'],
            'csrfToken' => csrf_token(),
            'approveUrl' => route('passport.authorizations.approve'),
            'denyUrl' => route('passport.authorizations.deny'),
            'accountName' => $user->name,
        ])->toResponse($request);
    }

    /**
     * A caixa de correio do email do pedido, para as quotas por pessoa: os
     * aliases ("ana+1@", "a.n.a@gmail.com") contam como a mesma caixa.
     */
    private function inbox(Request $request): string
    {
        $email = $request->input('email');

        return (string) (is_string($email) ? PromoCode::inboxOf($email) : '');
    }

    /**
     * A caixa de correio, ou o IP quando o pedido nao traz email: sem isto,
     * todos os pedidos sem email partilhavam a chave vazia, e tres deles
     * davam 429 a qualquer um (em vez do erro de validacao).
     */
    private function inboxOrIp(Request $request): string
    {
        $inbox = $this->inbox($request);

        return $inbox !== '' ? 'mail:'.$inbox : 'ip:'.ClientIp::key($request);
    }

    /**
     * O segundo nivel de um limite por IP: em IPv6, a /48 inteira
     * (ClientIp::wideKey), com tetos varias vezes maiores que os da /64.
     * Com uma /48 (65 536 /64, de graca num tunnelbroker) cada limite por IP
     * multiplicava-se por 65 536 (revisao de seguranca de 2026-12-10). Num
     * IPv4 nao ha nada a juntar: fica so o de sempre.
     *
     * @return list<Limit>
     */
    private function wide(Request $request, string $name, ?int $perMinute = null, ?int $perDay = null, ?int $perHour = null): array
    {
        $wide = ClientIp::wideKey($request);

        if ($wide === null) {
            return [];
        }

        return array_values(array_filter([
            $perMinute === null ? null : Limit::perMinute($perMinute)->by("{$name}:wide:{$wide}"),
            $perHour === null ? null : Limit::perHour($perHour)->by("{$name}:wide-hour:{$wide}"),
            $perDay === null ? null : Limit::perDay($perDay)->by("{$name}:wide-day:{$wide}"),
        ]));
    }

    protected function configureRateLimiting(): void
    {
        // Por token (e nao por IP): os pedidos do claude.ai vem todos dos
        // servidores da Anthropic, e um limite por IP juntava toda a gente.
        RateLimiter::for('mcp', function (Request $request): Limit {
            $user = $request->user();
            $key = $user instanceof User
                ? (CurrentToken::id($user) ?? 'user-'.$user->getKey())
                : 'ip-'.ClientIp::key($request);

            return Limit::perMinute(60)->by('mcp:'.$key);
        });

        // O registo dinamico e publico (e assim que o claude.ai se apresenta):
        // cinco por hora por IP chega para ligar, e nao para encher a tabela.
        RateLimiter::for('mcp-register', fn (Request $request): Limit => Limit::perHour(5)->by('mcp-register:'.ClientIp::key($request)));

        RateLimiter::for('mcp-token', fn (Request $request): Limit => Limit::perMinute(30)->by('mcp-token:'.ClientIp::key($request)));

        // Os avisos da Etsy: porta publica, guardada pela assinatura. O teto
        // e para quem a tenta adivinhar — a Etsy fica muito abaixo dele.
        // As conversas da montra: portas publicas. Abrir: 5 por minuto e 20
        // por dia por IP, e 10 por dia por email. Responder: por link.
        // O email conta pela caixa de correio (PromoCode::inboxOf): "ana+1@"
        // e "a.n.a@gmail.com" eram quotas diferentes para a mesma caixa
        // (segunda ronda da revisao de seguranca de 2026-11-27).
        RateLimiter::for('conversations', fn (Request $request): array => [
            Limit::perMinute(5)->by('conversations:ip:'.ClientIp::key($request)),
            Limit::perDay(20)->by('conversations:day:'.ClientIp::key($request)),
            Limit::perDay(10)->by('conversations:inbox:'.$this->inbox($request)),
            ...$this->wide($request, 'conversations', perMinute: 20, perDay: 100),
        ]);

        // Os links dos emails da newsletter (confirmar, sair, preferencias):
        // portas publicas, guardadas pela assinatura ou pelo segredo. 30 por
        // minuto por IP chegam para quem abre e clica; nao para adivinhar.
        RateLimiter::for('newsletter-links', fn (Request $request): Limit => Limit::perMinute(30)->by('newsletter-links:'.ClientIp::key($request)));

        // Os links dos emails para o site (`/e/{token}`): 60 cliques contados
        // por minuto por IP. Lido pelo EmailLinkController, nao pelo
        // middleware `throttle`: acima do limite redireciona sem contar.
        RateLimiter::for('email-links', fn (Request $request): Limit => Limit::perMinute(60)->by('email-links:'.ClientIp::key($request)));

        // O beacon das visitas (`POST /v`): uma pagina vista e um ping a cada
        // 45 s. 120 por minuto e 3 000 por dia por IP; acima dele a resposta
        // e 429 e a visita nao conta.
        RateLimiter::for('visit-beacon', fn (Request $request): array => [
            Limit::perMinute(120)->by('visit-beacon:'.ClientIp::key($request)),
            Limit::perDay(3000)->by('visit-beacon:day:'.ClientIp::key($request)),
            ...$this->wide($request, 'visit-beacon', perMinute: 480, perDay: 12000),
        ]);

        // O carrinho: 60 escritas por minuto por IP (um duplo clique nao chega
        // la, um robo sim), e 600 por dia, para um robo lento tambem parar
        // (cada carrinho novo e uma linha na BD).
        RateLimiter::for('cart', fn (Request $request): array => [
            Limit::perMinute(60)->by('cart:'.ClientIp::key($request)),
            Limit::perDay(600)->by('cart:day:'.ClientIp::key($request)),
            ...$this->wide($request, 'cart', perMinute: 240, perDay: 3000),
        ]);

        // Aplicar um codigo de desconto, no carrinho e no "finalizar": no
        // limite do carrinho dava para adivinhar codigos e para saber que
        // emails ja compraram (segunda ronda da revisao de seguranca).
        RateLimiter::for('promo', fn (Request $request): array => [
            Limit::perMinute(10)->by('promo:'.ClientIp::key($request)),
            Limit::perDay(60)->by('promo:day:'.ClientIp::key($request)),
            ...$this->wide($request, 'promo', perMinute: 40, perDay: 300),
        ]);

        // As duas portas publicas que tinham um throttle sem nome (preso ao IP
        // inteiro): o "avisar" da pagina em breve e o "Pagar" do link do
        // backoffice. Com nome, contam pela chave de cliente (a /64 em IPv6).
        RateLimiter::for('notify', fn (Request $request): array => [
            Limit::perMinute(6)->by('notify:'.ClientIp::key($request)),
            ...$this->wide($request, 'notify', perMinute: 30),
        ]);
        RateLimiter::for('payment-link', fn (Request $request): Limit => Limit::perMinute(10)->by('payment-link:'.ClientIp::key($request)));

        // O "Avisa-me quando voltar" da pagina do produto: 5 por minuto por
        // IP chegam para quem pede duas ou tres pecas, nao para encher a
        // tabela; 20 por dia chegam para uma casa inteira atras do mesmo IP.
        // Por caixa de correio (PromoCode::inboxOf), 10 por dia: sem isto,
        // "ana+1@", "ana+2@"... tinham cada um a sua quota de avisos, e cada
        // aviso e um email da loja a quem nunca o pediu (revisao de 2026-12).
        RateLimiter::for('stock-alert', fn (Request $request): array => [
            Limit::perMinute(5)->by('stock-alert:'.ClientIp::key($request)),
            Limit::perDay(20)->by('stock-alert:day:'.ClientIp::key($request)),
            Limit::perDay(10)->by('stock-alert:inbox:'.$this->inboxOrIp($request)),
            ...$this->wide($request, 'stock-alert', perMinute: 20, perDay: 100),
        ]);

        // A inscricao na newsletter, no rodape: cada uma manda um email a um
        // endereco que o visitante escolhe. Cinco por minuto por IP chegam para
        // quem se engana; 20 por dia, para uma casa inteira atras do mesmo IP.
        // Tres por dia por caixa de correio: a pausa de 10 minutos e por
        // endereco, e com aliases ("ana+1@", "a.n.a@") e IPv6 enchia-se uma
        // caixa de emails de confirmacao (revisao de 2026-12).
        RateLimiter::for('newsletter-signup', fn (Request $request): array => [
            Limit::perMinute(5)->by('newsletter-signup:'.ClientIp::key($request)),
            Limit::perDay(20)->by('newsletter-signup:day:'.ClientIp::key($request)),
            Limit::perDay(3)->by('newsletter-signup:inbox:'.$this->inboxOrIp($request)),
            ...$this->wide($request, 'newsletter-signup', perMinute: 20, perDay: 100),
        ]);

        // A escolha do aviso de cookies: cada uma grava uma linha de prova.
        // Pela chave de cliente (a /64 em IPv6), com teto diario: o
        // `throttle:20,1` contava cada endereco IPv6 a parte.
        RateLimiter::for('cookie-consent', fn (Request $request): array => [
            Limit::perMinute(20)->by('cookie-consent:'.ClientIp::key($request)),
            Limit::perDay(200)->by('cookie-consent:day:'.ClientIp::key($request)),
            ...$this->wide($request, 'cookie-consent', perMinute: 80, perDay: 1000),
        ]);

        // O cadeado do login (/acesso/<segredo>): adivinhar o segredo.
        RateLimiter::for('login-gate', fn (Request $request): Limit => Limit::perMinute(10)->by('login-gate:'.ClientIp::key($request)));

        // O 1.o passo do /finalizar grava um email no carrinho. Barato, mas e
        // por onde se experimentam emails: 20 por minuto e 100 por dia por IP.
        RateLimiter::for('checkout-email', fn (Request $request): array => [
            Limit::perMinute(20)->by('checkout-email:'.ClientIp::key($request)),
            Limit::perDay(100)->by('checkout-email:day:'.ClientIp::key($request)),
            ...$this->wide($request, 'checkout-email', perMinute: 80, perDay: 400),
        ]);

        // O "Pagar": cada um abre uma sessao no Stripe. Dez por minuto por IP
        // chegam para quem se engana nos dados, nao para um robo; 60 por dia
        // chegam para uma casa inteira atras do mesmo IP.
        RateLimiter::for('checkout', fn (Request $request): array => [
            Limit::perMinute(10)->by('checkout:'.ClientIp::key($request)),
            Limit::perDay(60)->by('checkout:day:'.ClientIp::key($request)),
            ...$this->wide($request, 'checkout', perMinute: 40, perDay: 300),
        ]);

        // Responder: por link e tambem por IP. So por link, um IP abria duas
        // conversas e respondia sem parar, com anexos (segunda ronda da
        // revisao de seguranca; a quota de bytes esta no ConversationService).
        RateLimiter::for('conversation-reply', function (Request $request): array {
            $token = hash('sha256', (string) $request->route('token'));

            return [
                Limit::perMinute(10)->by('conversation-reply:'.$token),
                Limit::perDay(100)->by('conversation-reply:conv:'.$token),
                Limit::perMinute(10)->by('conversation-reply:ip:'.ClientIp::key($request)),
                Limit::perDay(60)->by('conversation-reply:day:'.ClientIp::key($request)),
            ];
        });

        RateLimiter::for('conversation-resend', fn (Request $request): array => [
            Limit::perMinute(3)->by('conversation-resend:'.ClientIp::key($request)),
            Limit::perDay(10)->by('conversation-resend:inbox:'.$this->inbox($request)),
        ]);

        // Os links de entrada no email: 3 por 10 minutos por email e 10 por
        // hora por IP. O limite e o mesmo para qualquer email, exista a conta
        // ou nao, e corre antes de se procurar seja o que for: o 429 nao diz
        // nada sobre quem tem conta, e nao sai mais nenhum email. Sem email no
        // pedido (o "guardar os dados" da pagina da compra), conta o link da
        // compra a partir daquele IP.
        //
        // Segunda ronda da revisao de seguranca de 2026-11-27: o limite curto
        // passa a email + IP (so por email, qualquer um de outro IP mantinha a
        // pessoa sem conseguir pedir o link) e ha um teto diario pela caixa de
        // correio (os aliases "ana+1@" contavam como emails diferentes).
        RateLimiter::for('customer-login', function (Request $request): array {
            $email = $request->input('email');
            $inbox = is_string($email) ? PromoCode::inboxOf($email) : null;

            return $inbox !== null
                ? [
                    Limit::perHour(10)->by('customer-login:ip:'.ClientIp::key($request)),
                    Limit::perMinutes(10, 3)->by('customer-login:email:'.$inbox.'|'.ClientIp::key($request)),
                    Limit::perDay(15)->by('customer-login:inbox:'.$inbox),
                    ...$this->wide($request, 'customer-login', perHour: 50),
                ]
                : [
                    Limit::perHour(10)->by('customer-login:ip:'.ClientIp::key($request)),
                    Limit::perMinutes(10, 3)->by('customer-login:link:'.ClientIp::key($request).':'.hash('sha256', (string) $request->route('token'))),
                    ...$this->wide($request, 'customer-login', perHour: 50),
                ];
        });

        // Entrar na conta de cliente com a palavra-passe (POST /entrar) e
        // muda-la em /conta. Como o `login` da equipa: email + IP por minuto,
        // e um teto por hora so pelo email, para muitos IPs nao tentarem sem
        // fim contra a mesma conta. Sem email (o /conta), conta o IP.
        RateLimiter::for('customer-password', function (Request $request): array {
            // Mudar a palavra-passe na conta: a atual e o que se adivinha, e
            // quem tem uma sessao roubada muda de IP a vontade. Limite pela
            // conta, alem do IP (revisao de seguranca de 2026-12-12).
            //
            // So na rota de mudar a palavra-passe: no POST /entrar quem tem
            // sessao iniciada esta a tentar o email de OUTRA pessoa, e o limite
            // que conta e o por email (o teto por vitima), nao o da conta de
            // quem tenta (revisao de seguranca de 2026-12-12, 2.a ronda).
            $customer = $request->user('customer');

            if ($customer !== null && $request->routeIs('store.account.password', 'i18n.store.account.password')) {
                return [
                    Limit::perMinute(5)->by('customer-password:ip:'.ClientIp::key($request)),
                    Limit::perHour(10)->by('customer-password:user:'.$customer->getAuthIdentifier()),
                ];
            }

            $email = $request->input('email');
            $inbox = is_string($email) ? PromoCode::inboxOf($email) : null;

            return $inbox !== null
                ? [
                    Limit::perMinute(5)->by('customer-password:email:'.$inbox.'|'.ClientIp::key($request)),
                    Limit::perHour(20)->by('customer-password:inbox:'.$inbox),
                    ...$this->wide($request, 'customer-password', perHour: 100),
                ]
                : [
                    Limit::perMinute(5)->by('customer-password:ip:'.ClientIp::key($request)),
                ];
        });

        // O botao "Entrar" de um link (POST /entrar/{token}/confirmar). Noutro
        // browser pede-se o email completo, e a pagina mostra-o mascarado
        // ("a***@exemplo.pt"): sem limite, quem apanhasse o link de outra
        // pessoa ia tentando o resto. 5 por link em 10 minutos (o link dura
        // 20), seja de que IP for, e 10 por minuto por IP para quem junta
        // varios links. Quem entra a primeira, como quase todos, nem o sente
        // (revisao do push de 2026-11-27).
        RateLimiter::for('login-link-enter', fn (Request $request): array => [
            Limit::perMinutes(10, 5)->by('login-link-enter:link:'.hash('sha256', (string) $request->route('token'))),
            Limit::perMinute(10)->by('login-link-enter:ip:'.ClientIp::key($request)),
        ]);

        // "Continuar com o Google": nao sai nenhum email, mas cada POST abre
        // uma ida ao Google. 10 por hora por IP, como os links de entrada.
        RateLimiter::for('google-login', fn (Request $request): Limit => Limit::perHour(10)->by('google-login:ip:'.ClientIp::key($request)));

        RateLimiter::for('etsy-webhook', fn (Request $request): Limit => Limit::perMinute(120)->by('etsy-webhook:'.ClientIp::key($request)));

        // Os avisos do Stripe: o mesmo, com mais folga — um reembolso ou um
        // lote de pagamentos manda varios de seguida.
        RateLimiter::for('stripe-webhook', fn (Request $request): Limit => Limit::perMinute(300)->by('stripe-webhook:'.ClientIp::key($request)));

        // Os avisos da Brevo: um lote de devolucoes chega de seguida.
        RateLimiter::for('email-webhook', fn (Request $request): Limit => Limit::perMinute(300)->by('email-webhook:'.ClientIp::key($request)));
    }

    /**
     * O link do email de reset sai do APP_URL e nao do pedido, como o link
     * de entrada dos clientes (CustomerLoginLinks): com um Host forjado (um
     * "default site" do proxy que caisse nesta app) o token ia parar a outro
     * dominio. O email sai dentro do pedido de quem o pede, nao na fila.
     */
    protected function configurePasswordResetLinks(): void
    {
        ResetPassword::createUrlUsing(fn (User $user, string $token): string => rtrim((string) config('app.url'), '/')
            .route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()], false));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Em producao todos os links saem em https, mesmo os gerados fora de
        // um pedido (emails na fila, scheduler, comandos) e mesmo que o
        // APP_URL tenha ficado em http por engano. O redirect dos pedidos em
        // http esta no ForceHttps.
        if (app()->isProduction() && config('security.force_https')) {
            URL::forceScheme('https');
        }

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // O bootstrap-env.sh so escreve APP_DEBUG=false e os cookies seguros
        // quando CRIA o .env; um .env antigo ou copiado a mao do .env.example
        // (APP_DEBUG=true, SESSION_SECURE_COOKIE=false) passava sem aviso. Em
        // producao estes dois valores nao dependem do .env: o debug mostrava
        // stack traces com caminhos e dados do pedido, e um cookie de sessao
        // sem Secure podia sair em http. Os outros ambientes ficam como estao.
        if (app()->isProduction()) {
            config([
                'app.debug' => false,
                'session.secure' => true,
            ]);
        }

        // As regras de forca valiam SO em producao, e fora dela o `null` nao
        // significa "sem regras": o Laravel cai no Password::min(8) dele. Ou
        // seja, um staging aceitava oito caracteres sem exigencia nenhuma de
        // complexidade — e um staging com dados a serio e um alvo a serio.
        Password::defaults(function (): ?Password {
            // Nos testes fica o default do framework. As factories e os testes
            // de autenticacao usam passwords simples, e endurecer aqui obrigava
            // a reescrever dezenas de testes sem provar nada sobre producao.
            if (app()->environment('testing')) {
                return null;
            }

            $rules = Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols();

            // O uncompromised() consulta a HaveIBeenPwned por HTTP. Em producao
            // a espera vale a pena; em dev punha o formulario de password
            // dependente de haver rede, e a falhar sem explicacao quando nao ha.
            return app()->isProduction() ? $rules->uncompromised() : $rules;
        });
    }
}
