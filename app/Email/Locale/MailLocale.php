<?php

namespace App\Email\Locale;

use App\Marketing\Purchases;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\StoreSettings;

/**
 * O unico sitio que decide a lingua de um email.
 *
 * A lingua de cada pessoa e a do site onde deu o email (a que a montra tinha
 * no pedido: `Subscriptions`, o checkout, o login...). Os `for...` devolvem o
 * que esta guardado, que pode faltar (quem existia antes desta fase) ou ser de
 * uma lingua que a loja entretanto desligou. Quem manda passa-o por
 * `effective()`, que e o que decide: com o interruptor desligado, portugues.
 */
final class MailLocale
{
    /**
     * A lingua a usar: o primeiro candidato que existe e que a loja tem
     * ligada, senao a de omissao. Nao olha para o interruptor.
     */
    public static function pick(?string ...$candidates): string
    {
        $store = app(StoreSettings::class);

        foreach ($candidates as $candidate) {
            if ($candidate !== null && self::isKnown($candidate) && $store->hasLocale($candidate)) {
                return $candidate;
            }
        }

        return self::default();
    }

    /**
     * A lingua com que um email sai, dada a que esta guardada: portugues
     * enquanto o interruptor estiver desligado.
     */
    public static function effective(?string $stored): string
    {
        return app(LocalizedEmails::class)->enabled() ? self::pick($stored) : self::default();
    }

    /**
     * A da encomenda, depois a do checkout que a criou, depois a da conta com
     * o mesmo email. So as encomendas da loja (`website`, e nao escritas no
     * backoffice) tem lingua: as em maos e as da Etsy nao a tem e saem em
     * portugues (null), mesmo que o mesmo email tenha uma conta noutra
     * lingua.
     */
    public static function forOrder(Order $order): ?string
    {
        // Escrita no backoffice (`created_by_user_id`), mesmo com o canal
        // `website`, nao e uma compra da loja (a regra do `Attribution::eligible`).
        if ($order->sales_channel !== 'website' || $order->created_by_user_id !== null) {
            return null;
        }

        if (self::usable($order->locale)) {
            return $order->locale;
        }

        $checkout = Checkout::query()->where('order_id', $order->getKey())->value('locale');

        if (is_string($checkout) && self::usable($checkout)) {
            return $checkout;
        }

        return self::userLocaleByEmail((string) $order->email);
    }

    public static function forCheckout(Checkout $checkout): ?string
    {
        return self::usable($checkout->locale) ? $checkout->locale : null;
    }

    public static function forUser(User $user): ?string
    {
        return self::usable($user->locale) ? $user->locale : null;
    }

    /** A da inscricao, depois a do utilizador (pela ligacao ou, sem ela, pelo email). */
    public static function forSubscription(NewsletterSubscription $subscription): ?string
    {
        if (self::usable($subscription->locale)) {
            return $subscription->locale;
        }

        if ($subscription->user_id !== null) {
            $linked = User::query()->whereKey($subscription->user_id)->value('locale');

            if (is_string($linked) && self::usable($linked)) {
                return $linked;
            }
        }

        return self::userLocaleByEmail($subscription->email);
    }

    /** A do utilizador com este email normalizado, depois a da inscricao. */
    public static function forEmail(string $email): ?string
    {
        $user = self::userLocaleByEmail($email);

        if ($user !== null) {
            return $user;
        }

        $normalized = PromoCode::normalizeEmail($email);

        if ($normalized === null) {
            return null;
        }

        $subscription = NewsletterSubscription::query()
            ->where('email', $normalized)
            ->value('locale');

        return is_string($subscription) && self::usable($subscription) ? $subscription : null;
    }

    public static function isDefault(string $locale): bool
    {
        return $locale === self::default();
    }

    /**
     * Um valor que se pode guardar: uma lingua que o config conhece. E o que
     * a captura grava (nunca um texto qualquer vindo de fora).
     */
    public static function isKnown(string $locale): bool
    {
        return array_key_exists($locale, (array) config('locales.available'));
    }

    /**
     * As linguas que a loja tem ligadas (as do config, pela mesma ordem): as
     * que o backoffice e o MCP oferecem para escrever os textos.
     *
     * @return array<int, string>
     */
    public static function offered(): array
    {
        $store = app(StoreSettings::class);

        return array_values(array_filter(
            array_keys((array) config('locales.available')),
            fn (string $locale): bool => $store->hasLocale($locale),
        ));
    }

    /** Uma lingua que o config conhece e que a loja tem ligada. */
    public static function isOffered(string $locale): bool
    {
        return self::isKnown($locale) && app(StoreSettings::class)->hasLocale($locale);
    }

    /** `$locale` se for conhecida, senao null: para gravar. */
    public static function storable(?string $locale): ?string
    {
        return $locale !== null && self::isKnown($locale) ? $locale : null;
    }

    private static function default(): string
    {
        return (string) config('locales.default');
    }

    private static function usable(?string $locale): bool
    {
        return $locale !== null && self::isKnown($locale);
    }

    private static function userLocaleByEmail(string $email): ?string
    {
        $normalized = PromoCode::normalizeEmail($email);

        if ($normalized === null) {
            return null;
        }

        $locale = User::query()
            ->whereRaw(Purchases::emailExpression().' = ?', [$normalized])
            ->whereNotNull('locale')
            ->orderBy('id')
            ->value('locale');

        return is_string($locale) && self::usable($locale) ? $locale : null;
    }
}
