<?php

namespace App\Customers;

use App\Email\Locale\MailLocale;
use App\Mail\CustomerAccountExistsMail;
use App\Mail\CustomerRegistrationMail;
use App\Models\CustomerRegistration;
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
 * Criar conta na montra com email e palavra-passe, confirmada por email.
 *
 * A palavra-passe escolhida fica no registo pendente e so passa para a conta
 * quando o email se confirma. Se fosse logo para um cliente-sombra (a conta
 * que uma compra sem sessao cria), quem registasse o email de outra pessoa
 * ficava com a palavra-passe da conta dela assim que ela carregasse num email
 * "confirma a tua conta" que nao pediu. Por isso a confirmacao tambem pede a
 * palavra-passe: so quem criou o registo a sabe.
 *
 * Quem chama responde sempre o mesmo: o registo nunca diz se o email tem conta.
 */
class CustomerRegistrations
{
    private const TOKEN_LENGTH = 64;

    private const VALID_HOURS = 24;

    public function __construct(
        private CustomerDirectory $directory,
    ) {}

    /**
     * Novo email ou cliente-sombra: fica um registo pendente e sai o email de
     * confirmacao. Cliente ja confirmado: sai o "ja tens conta", e a conta nao
     * muda. Equipa, conta desativada ou email ambiguo: nao sai nada.
     */
    public function register(string $name, string $email, string $password, bool $newsletter, ?string $returnTo = null, ?string $locale = null): void
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null) {
            return;
        }

        // O bcrypt antes de tudo, em todos os caminhos: feito so para os
        // emails novos, o tempo de resposta dizia quem ja tem conta ou e da
        // equipa (revisao de seguranca de 2026-12-12).
        $passwordHash = Hash::make($password);
        $owner = $this->directory->loginOwner($email);

        if ($owner === false) {
            return;
        }

        $mailLocale = MailLocale::effective(MailLocale::storable($locale) ?? MailLocale::forEmail($email));

        if ($owner instanceof User && $owner->email_verified_at !== null) {
            Mail::to($email)->locale($mailLocale)->queue(new CustomerAccountExistsMail(
                $this->url('/entrar'),
                $this->url('/entrar/recuperar'),
            ));

            return;
        }

        $this->issue($email, trim($name), $passwordHash, $newsletter, SafeReturnPath::from($returnTo), MailLocale::storable($locale), $mailLocale);
    }

    /**
     * "Reenviar o email": so para um registo pendente que ainda exista (mesmo
     * expirado, desde que nao usado), com os mesmos dados e um link novo.
     */
    public function resend(string $email, ?string $locale = null): void
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null || $this->directory->loginOwner($email) === false) {
            return;
        }

        $pending = CustomerRegistration::query()
            ->where('email', $email)
            ->whereNull('used_at')
            ->latest('id')
            ->first();

        if ($pending === null) {
            return;
        }

        $storable = MailLocale::storable($locale) ?? $pending->locale;
        $mailLocale = MailLocale::effective($storable ?? MailLocale::forEmail($email));

        $this->issue($email, $pending->name, $pending->password, $pending->newsletter, $pending->return_to, $storable, $mailLocale);
    }

    /**
     * Ha um registo por confirmar deste email com esta palavra-passe? Serve
     * para o "Entrar" dizer "ainda nao confirmaste" a quem a escreveu certa,
     * e a mais ninguem.
     */
    public function awaitsConfirmation(string $email, string $password): bool
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null) {
            return false;
        }

        // So ha um por usar de cada vez (o `issue` mata os anteriores). Sem
        // nenhum, o mesmo bcrypt contra o engodo: o tempo nao diz que ha um
        // registo por confirmar.
        $hash = CustomerRegistration::query()
            ->where('email', $email)
            ->whereNull('used_at')
            ->latest('id')
            ->value('password');

        $matches = Hash::check($password, is_string($hash) ? $hash : DecoyHash::value());

        return is_string($hash) && $matches;
    }

    /** O email de um link que ainda serve, sem o gastar. */
    public function pendingEmail(string $token): ?string
    {
        $email = $this->valid($token)->value('email');

        return is_string($email) ? $email : null;
    }

    /**
     * Confirma o registo: gasta o link, cria a conta (ou da a palavra-passe ao
     * cliente-sombra), prova o email e devolve o cliente. Null se o link ja
     * nao serve, se a palavra-passe nao e a do registo (o link nao se gasta),
     * ou se o email deixou de poder entrar.
     *
     * @return array{user: User, newsletter: bool, returnTo: string|null}|null
     */
    public function confirm(string $token, string $password, ?string $locale = null): ?array
    {
        $registration = $this->valid($token)->first();

        if ($registration === null || ! Hash::check($password, $registration->password)) {
            return null;
        }

        [$user, $firstProof] = DB::transaction(function () use ($registration, $locale): array {
            // Atomico: de dois pedidos com o mesmo link, so um muda a linha.
            $claimed = $this->valid(null, $registration->id)->update(['used_at' => now()]);

            if ($claimed === 0) {
                return [null, false];
            }

            // Os outros registos por confirmar deste email morrem.
            CustomerRegistration::query()
                ->where('email', $registration->email)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            $owner = $this->directory->loginOwner($registration->email);

            // Um registo nunca muda a palavra-passe de uma conta ja provada
            // (pelo Google, ou pelo "Esqueci-me" depois de se registar): so
            // cria a conta ou da a primeira ao cliente-sombra.
            if ($owner === false || ($owner instanceof User && $owner->email_verified_at !== null)) {
                return [null, false];
            }

            if ($owner === null) {
                $owner = new User([
                    'name' => $registration->name,
                    'email' => $registration->email,
                    'locale' => MailLocale::storable($locale) ?? $registration->locale,
                ]);
            } elseif ($owner->givenName() === '') {
                // O cliente-sombra tinha por nome a parte do email antes do @.
                $owner->name = $registration->name;
            }

            // O hash vem do registo tal e qual (o cast `hashed` nao o refaz).
            $owner->password = $registration->password;
            $owner->setRememberToken(Str::random(60));
            $owner->save();
            $this->directory->endPendingLinks($registration->email);

            $this->directory->rememberLocale($owner, $locale ?? $registration->locale);

            return [$owner, $this->directory->proveEmail($owner)];
        });

        if ($user === null) {
            return null;
        }

        if ($firstProof) {
            event(new Registered($user));
        }

        return [
            'user' => $user,
            'newsletter' => $registration->newsletter,
            'returnTo' => SafeReturnPath::from($registration->return_to),
        ];
    }

    private function issue(string $email, string $name, string $passwordHash, bool $newsletter, ?string $returnTo, ?string $locale, string $mailLocale): void
    {
        $token = Str::random(self::TOKEN_LENGTH);

        DB::transaction(function () use ($email, $name, $passwordHash, $newsletter, $returnTo, $locale, $token): void {
            // Um link de cada vez: o ultimo pedido e o que vale.
            CustomerRegistration::query()
                ->where('email', $email)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            CustomerRegistration::query()->create([
                'email' => $email,
                'name' => $name,
                'password' => $passwordHash,
                'token_hash' => hash('sha256', $token),
                'newsletter' => $newsletter,
                'locale' => $locale,
                'return_to' => $returnTo,
                'expires_at' => now()->addHours(self::VALID_HOURS),
            ]);
        });

        Mail::to($email)->locale($mailLocale)->queue(new CustomerRegistrationMail($this->url('/criar-conta/'.$token)));
    }

    /**
     * Do APP_URL e nao do pedido: com um Host forjado, o link do email levava
     * o segredo a outro dominio.
     */
    private function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/').LocalizedUrl::path($path);
    }

    /** @return Builder<CustomerRegistration> */
    private function valid(?string $token, ?int $id = null): Builder
    {
        return CustomerRegistration::query()
            ->when($token !== null, fn (Builder $query) => $query->where('token_hash', hash('sha256', (string) $token)))
            ->when($id !== null, fn (Builder $query) => $query->whereKey($id))
            ->whereNull('used_at')
            ->where('expires_at', '>', now());
    }
}
