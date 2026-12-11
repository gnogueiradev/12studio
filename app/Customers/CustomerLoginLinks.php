<?php

namespace App\Customers;

use App\Email\Locale\MailLocale;
use App\Mail\CustomerLoginLinkMail;
use App\Models\CustomerLoginToken;
use App\Models\PromoCode;
use App\Models\User;
use App\Support\LocalizedUrl;
use App\Support\SafeReturnPath;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Entrar na conta de cliente com um link no email, sem password.
 *
 * O link e de uso unico e vale 20 minutos. Do segredo so se guarda o sha256:
 * quem ler a base de dados nao entra como ninguem. A equipa e as contas
 * desativadas nunca entram por aqui, e quem pede nunca fica a saber se o email
 * tem conta (quem chama responde sempre o mesmo).
 */
class CustomerLoginLinks
{
    private const TOKEN_LENGTH = 64;

    private const VALID_MINUTES = 20;

    public function __construct(
        private CustomerDirectory $directory,
    ) {}

    /**
     * Manda o link, no idioma em que foi pedido. Para a equipa, uma conta
     * desativada ou um email ambiguo nao sai nada. `$returnTo` e a pagina de
     * onde se pediu o link: so se guarda o que passa no SafeReturnPath.
     * `$locale` e a lingua dessa pagina (a do email, se o interruptor estiver
     * ligado); sem ela, a da conta.
     */
    public function send(string $email, ?string $returnTo = null, ?string $locale = null): void
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null || $this->directory->loginOwner($email) === false) {
            return;
        }

        $token = Str::random(self::TOKEN_LENGTH);

        CustomerLoginToken::query()->create([
            'email' => $email,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(self::VALID_MINUTES),
            'return_to' => SafeReturnPath::from($returnTo),
        ]);

        // Do APP_URL e nao do pedido: com um Host forjado, o link do email
        // levava o segredo a outro dominio.
        $url = rtrim((string) config('app.url'), '/').LocalizedUrl::path('/entrar/'.$token);

        // Na lingua da pagina onde se pediu (a do link); sem pedido da montra,
        // na que a conta tem guardada. O `MailLocale` decide se sai nela.
        $mailLocale = MailLocale::effective(MailLocale::storable($locale) ?? MailLocale::forEmail($email));

        Mail::to($email)->locale($mailLocale)->queue(new CustomerLoginLinkMail($url));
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
     * Gasta o link e devolve o cliente, criado se ainda nao existir. Null se o
     * link ja foi usado, expirou, ou e de alguem que nao entra por aqui.
     *
     * A primeira prova do email (o `email_verified_at` passa de vazio a
     * preenchido) traz as encomendas antigas desse email que ainda nao tem
     * conta, e e o registo: dispara o `Registered` (o codigo de boas-vindas).
     *
     * `$locale` e a lingua da pagina onde se entrou: a conta fica com ela.
     */
    public function enter(string $token, ?string $locale = null): ?User
    {
        [$user, $firstProof] = DB::transaction(function () use ($token, $locale): array {
            // Atomico: de dois pedidos com o mesmo link, so um muda a linha.
            $claimed = $this->valid($token)->update(['used_at' => now()]);

            if ($claimed === 0) {
                return [null, false];
            }

            $email = (string) CustomerLoginToken::query()->where('token_hash', hash('sha256', $token))->value('email');

            // Os outros links por usar deste email morrem: entrou-se, e um
            // link antigo esquecido na caixa nao fica valido mais 20 minutos
            // (2.a ronda de seguranca de 2026-12-10).
            CustomerLoginToken::query()
                ->where('email', $email)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);
            $user = $this->directory->loginOwner($email);

            if ($user === false) {
                return [null, false];
            }

            $user ??= User::query()->create([
                'name' => Str::before($email, '@'),
                'email' => $email,
                'password' => Hash::make(Str::password(32)),
                'locale' => MailLocale::storable($locale),
            ]);

            $this->directory->rememberLocale($user, $locale);

            return [$user, $this->directory->proveEmail($user)];
        });

        if ($user !== null && $firstProof) {
            event(new Registered($user));
        }

        return $user;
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
