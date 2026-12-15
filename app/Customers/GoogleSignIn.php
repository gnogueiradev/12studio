<?php

namespace App\Customers;

use App\Email\Locale\MailLocale;
use App\Models\PromoCode;
use App\Models\User;
use App\Stats\DailyCounter;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Que conta e a de quem volta do Google.
 *
 * So com o email verificado pelo Google. Primeiro pelo identificador do Google
 * (o `sub`, em `users.google_id`): a conta ligada entra, mesmo que o email no
 * Google tenha mudado, e o email da conta nao muda. Depois pelo email: o
 * cliente que o tem fica ligado a este Google. Sem conta, cria-se uma. A
 * equipa, as contas desativadas, os emails ambiguos e uma conta ja ligada a
 * outro Google nunca entram: null, e quem chama responde sempre o mesmo.
 */
class GoogleSignIn
{
    private const NAME_MAX_LENGTH = 255;

    public function __construct(
        private CustomerDirectory $directory,
    ) {}

    /** So com as duas chaves no `.env`: sem elas, o botao nem aparece. */
    public static function enabled(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    /** `$locale`: a que a sessao guardou para a volta do Google (a da montra onde se carregou no botao). */
    public function resolve(string $googleId, string $email, bool $emailVerified, ?string $name, ?string $locale = null): ?User
    {
        $email = PromoCode::normalizeEmail($email);

        if (! $emailVerified || $googleId === '' || $email === null) {
            return null;
        }

        try {
            [$user, $firstProof] = DB::transaction(fn (): array => $this->account($googleId, $email, $name, $locale));
        } catch (UniqueConstraintViolationException) {
            // Dois regressos ao mesmo tempo criaram ou ligaram a mesma conta:
            // este recusa, e a pessoa tenta outra vez.
            return null;
        }

        if ($user !== null && $firstProof) {
            event(new Registered($user));
        }

        return $user;
    }

    /** @return array{0: User|null, 1: bool} */
    private function account(string $googleId, string $email, ?string $name, ?string $locale): array
    {
        $linked = User::query()->where('google_id', $googleId)->first();

        if ($linked !== null) {
            if ($linked->isStaff() || $linked->isDisabled()) {
                return [null, false];
            }

            $this->directory->rememberLocale($linked, $locale);

            return [$linked, $this->directory->proveEmail($linked)];
        }

        $user = $this->directory->loginOwner($email);

        if ($user === false) {
            return [null, false];
        }

        // Ja ligada a outro Google: nao e a mesma pessoa, e nada muda na conta.
        if ($user !== null && $user->google_id !== null) {
            return [null, false];
        }

        $shadow = $user !== null;

        if ($user === null) {
            $user = User::query()->create([
                'name' => $this->name($name, $email),
                'email' => $email,
                'password' => Hash::make(Str::password(32)),
                'locale' => MailLocale::storable($locale),
            ]);

            DailyCounter::bumpFunnel(DailyCounter::ACCOUNT);
        }

        $this->directory->rememberLocale($user, $locale);
        $user->forceFill(['google_id' => $googleId])->save();

        $firstProof = $this->directory->proveEmail($user);

        // O cliente-sombra de uma compra sem conta, ligado ao Google pela
        // primeira vez: tambem e uma conta nova (como o confirm() do registo).
        if ($shadow && $firstProof) {
            DailyCounter::bumpFunnel(DailyCounter::ACCOUNT);
        }

        return [$user, $firstProof];
    }

    private function name(?string $name, string $email): string
    {
        $name = trim((string) $name);

        return $name === '' ? Str::before($email, '@') : mb_substr($name, 0, self::NAME_MAX_LENGTH);
    }
}
