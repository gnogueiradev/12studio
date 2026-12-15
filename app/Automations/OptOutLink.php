<?php

namespace App\Automations;

use App\Customers\RepeatOffers;
use App\Email\EmailFamily;
use App\Email\Locale\SignedMailUrl;
use App\Models\AutomationRun;
use App\Models\NewsletterSubscription;
use App\Models\PromoCode;
use App\Models\User;
use App\Newsletter\Subscriptions;
use RuntimeException;

/**
 * A saida de um clique de cada email `customer` e `marketing` das
 * automacoes, para o rodape e para o `List-Unsubscribe`:
 *
 * - `customer`: a recusa das ofertas do cliente com esse email
 *   (`RepeatOffers::unsubscribeUrl`);
 * - `marketing`: a saida da inscricao confirmada (`Subscriptions::unsubscribeUrl`);
 * - o resto (`transactional`, `request`) nao tem saida: `null`.
 *
 * Quem devia ter saida e nao tem (sem conta, sem inscricao) tambem da
 * `null`: esse email nao deve sair (`no_base`).
 *
 * `$locale` e a lingua do email: noutra que nao a de omissao, os links do
 * corpo levam o prefixo (`/en/ofertas/sair/...`), assinados com ele; o
 * `List-Unsubscribe` nunca.
 */
final class OptOutLink
{
    public static function for(string $family, string $email, ?string $locale = null): ?string
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null) {
            return null;
        }

        return match ($family) {
            EmailFamily::CUSTOMER => self::customer($email, $locale),
            EmailFamily::MARKETING => self::marketing($email, $locale),
            default => null,
        };
    }

    /**
     * O centro de preferencias da newsletter, so para o marketing (o
     * `customer` e as ofertas da conta nao tem temas).
     */
    public static function preferencesFor(string $family, string $email, ?string $locale = null): ?string
    {
        $email = PromoCode::normalizeEmail($email);

        if ($family !== EmailFamily::MARKETING || $email === null) {
            return null;
        }

        $subscription = NewsletterSubscription::query()
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->where('email', $email)
            ->first();

        return $subscription === null ? null : app(Subscriptions::class)->preferencesUrl($subscription, $locale);
    }

    /**
     * A saida da corrida, na hora de sair. O gate acabou de confirmar a base;
     * sem saida, o email nao sai (lanca, sem o email na mensagem).
     */
    public static function requiredFor(AutomationRun $run, ?string $locale = null): string
    {
        if ($run->family === EmailFamily::REMINDER) {
            return self::forReminder($run, $locale);
        }

        return self::for((string) $run->family, $run->email, $locale)
            ?? throw new RuntimeException("A corrida #{$run->id} ja nao tem para onde sair.");
    }

    /**
     * "Nao quero mais lembretes": o link assinado da corrida do lembrete. So
     * se usa na corrida (o `for()` da `null` para `reminder`, porque a saida
     * nao depende do email mas da corrida que o mandou).
     */
    public static function forReminder(AutomationRun $run, ?string $locale = null): string
    {
        return SignedMailUrl::make('store.reminders.unsubscribe', ['run' => $run->id], $locale);
    }

    /**
     * Os cabecalhos da saida de um clique (RFC 8058), ou nenhum sem link.
     * Sempre o link sem prefixo de lingua (`SignedMailUrl::withoutPrefix`):
     * o POST de um clique nunca depende de a loja manter a lingua ligada.
     *
     * @return array<string, string>
     */
    public static function headers(?string $url): array
    {
        if ($url === null) {
            return [];
        }

        return [
            'List-Unsubscribe' => '<'.SignedMailUrl::withoutPrefix($url).'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ];
    }

    private static function customer(string $email, ?string $locale): ?string
    {
        $user = User::query()
            ->customers()
            ->whereRaw('lower(trim(email)) = ?', [$email])
            ->orderBy('id')
            ->first();

        return $user === null ? null : app(RepeatOffers::class)->unsubscribeUrl($user, $locale);
    }

    private static function marketing(string $email, ?string $locale): ?string
    {
        $subscription = NewsletterSubscription::query()
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->where('email', $email)
            ->first();

        return $subscription === null ? null : app(Subscriptions::class)->unsubscribeUrl($subscription, $locale);
    }
}
