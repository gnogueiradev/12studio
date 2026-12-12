<?php

namespace App\Customers;

use App\Email\Locale\MailLocale;
use App\Mail\CustomerLoginLinkMail;
use App\Mail\CustomerPasswordSetupMail;
use App\Models\CustomerLoginToken;
use App\Models\PromoCode;
use App\Models\User;
use App\Support\LocalizedUrl;
use App\Support\SafeReturnPath;
use Carbon\CarbonInterface;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * O link por email para definir a palavra-passe da conta de cliente: o
 * "Esqueci-me da palavra-passe", e a primeira palavra-passe de quem ja era
 * cliente (entrava por link, ou comprou sem conta). Entrar faz-se com a
 * palavra-passe (CustomerLoginController); contas novas, pelo registo
 * (CustomerRegistrations).
 *
 * O link e de uso unico e vale 20 minutos. Do segredo so se guarda o sha256:
 * quem ler a base de dados nao entra como ninguem. A equipa, as contas
 * desativadas e os emails sem conta nunca recebem nada, e quem pede nunca fica
 * a saber se o email tem conta (quem chama responde sempre o mesmo).
 */
class CustomerLoginLinks
{
    private const TOKEN_LENGTH = 64;

    private const VALID_MINUTES = 20;

    /** O link de `sendSetup`: chega sem a pessoa estar a espera dele. */
    public const SETUP_VALID_DAYS = 7;

    public function __construct(
        private CustomerDirectory $directory,
    ) {}

    /**
     * Manda o link, no idioma em que foi pedido. Pelo "Esqueci-me", so para
     * uma conta de cliente que ja existe (a sombra de uma compra conta): sem
     * conta, cria-se pelo registo. `$forPurchase` e o "Guarda os teus dados"
     * da pagina da compra: o email e o da encomenda, e a conta pode ainda nao
     * existir (o Multibanco por pagar), por isso o link tambem a cria. Para a
     * equipa, uma conta desativada ou um email ambiguo nunca sai nada.
     * `$returnTo` e a pagina de onde se pediu o link: so se guarda o que passa
     * no SafeReturnPath. `$locale` e a lingua dessa pagina (a do email, se o
     * interruptor estiver ligado); sem ela, a da conta.
     */
    public function send(string $email, ?string $returnTo = null, ?string $locale = null, bool $forPurchase = false): void
    {
        $email = PromoCode::normalizeEmail($email);
        $owner = $email === null ? false : $this->directory->loginOwner($email);

        if ($email === null || $owner === false || ($owner === null && ! $forPurchase)) {
            return;
        }

        $url = $this->issue($email, now()->addMinutes(self::VALID_MINUTES), SafeReturnPath::from($returnTo));

        // Na lingua da pagina onde se pediu (a do link); sem pedido da montra,
        // na que a conta tem guardada. O `MailLocale` decide se sai nela.
        $mailLocale = MailLocale::effective(MailLocale::storable($locale) ?? MailLocale::forEmail($email));

        Mail::to($email)->locale($mailLocale)->queue(new CustomerLoginLinkMail($url));
    }

    /**
     * Uma so vez, depois de a loja passar a ter palavras-passe: o cliente que
     * entrava por link recebe um para escolher a sua. E o link do
     * "Esqueci-me" (a mesma pagina, uso unico), mas vale 7 dias, e sai na
     * lingua da conta. Nada para a equipa, uma conta desativada ou um email
     * ambiguo. Devolve se saiu.
     */
    public function sendSetup(User $user): bool
    {
        $email = PromoCode::normalizeEmail((string) $user->email);
        $owner = $email === null ? false : $this->directory->loginOwner($email);

        if ($email === null || ! $owner instanceof User || ! $owner->is($user)) {
            return false;
        }

        $url = $this->issue($email, now()->addDays(self::SETUP_VALID_DAYS), null);

        Mail::to($email)->locale(MailLocale::effective(MailLocale::forEmail($email)))->queue(new CustomerPasswordSetupMail($url));

        return true;
    }

    /**
     * O email de um link que ainda serve, sem o gastar: a pagina do link so
     * mostra o botao, porque os leitores de email abrem os links sozinhos.
     */
    public function pendingEmail(string $token): ?string
    {
        $email = $this->valid($token)->value('email');

        return is_string($email) ? $email : null;
    }

    /**
     * Para onde voltar depois de entrar com este link, sem o gastar: le-se
     * antes de `enter`, que o gasta. Validado outra vez, para uma linha escrita
     * por outro caminho nunca mandar a pessoa para fora da loja.
     */
    public function pendingReturnPath(string $token): ?string
    {
        $path = $this->valid($token)->value('return_to');

        return is_string($path) ? SafeReturnPath::from($path) : null;
    }

    /**
     * Gasta o link, grava a palavra-passe nova e devolve o cliente, criado se
     * ainda nao existir (so um link da pagina da compra chega aqui sem conta).
     * Null se o link ja foi usado, expirou, ou e de alguem que nao entra por
     * aqui. O
     * `remember_token` roda: um "manter a sessao" antigo noutro aparelho deixa
     * de servir.
     *
     * A primeira prova do email (o `email_verified_at` passa de vazio a
     * preenchido) traz as encomendas antigas desse email que ainda nao tem
     * conta, e e o registo: dispara o `Registered` (o codigo de boas-vindas).
     *
     * `$locale` e a lingua da pagina onde se entrou: a conta fica com ela.
     */
    public function enter(string $token, string $password, ?string $locale = null): ?User
    {
        [$user, $firstProof] = DB::transaction(function () use ($token, $password, $locale): array {
            // Atomico: de dois pedidos com o mesmo link, so um muda a linha.
            $claimed = $this->valid($token)->update(['used_at' => now()]);

            if ($claimed === 0) {
                return [null, false];
            }

            $email = (string) CustomerLoginToken::query()->where('token_hash', hash('sha256', $token))->value('email');

            // Os outros links por usar deste email morrem, e os registos por
            // confirmar tambem: um deles desfazia a palavra-passe escolhida
            // agora (revisoes de seguranca de 2026-12-10 e 2026-12-12).
            $this->directory->endPendingLinks($email);
            $user = $this->directory->loginOwner($email);

            if ($user === false) {
                return [null, false];
            }

            $user ??= new User([
                'name' => Str::before($email, '@'),
                'email' => $email,
                'locale' => MailLocale::storable($locale),
            ]);
            $user->password = Hash::make($password);
            $user->setRememberToken(Str::random(60));
            $user->save();

            $this->directory->rememberLocale($user, $locale);

            return [$user, $this->directory->proveEmail($user)];
        });

        if ($user !== null && $firstProof) {
            event(new Registered($user));
        }

        return $user;
    }

    /** Guarda o link (so o sha256 do segredo) e devolve o endereco. */
    private function issue(string $email, CarbonInterface $expiresAt, ?string $returnTo): string
    {
        $token = Str::random(self::TOKEN_LENGTH);

        CustomerLoginToken::query()->create([
            'email' => $email,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt,
            'return_to' => $returnTo,
        ]);

        // Do APP_URL e nao do pedido: com um Host forjado, o link do email
        // levava o segredo a outro dominio.
        return rtrim((string) config('app.url'), '/').LocalizedUrl::path('/entrar/'.$token);
    }

    /** @return Builder<CustomerLoginToken> */
    private function valid(string $token): Builder
    {
        return CustomerLoginToken::query()
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('used_at')
            ->where('expires_at', '>', now());
    }
}
