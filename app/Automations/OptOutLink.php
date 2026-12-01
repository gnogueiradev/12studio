<?php

namespace App\Automations;

use App\Customers\RepeatOffers;
use App\Email\EmailFamily;
use App\Models\NewsletterSubscription;
use App\Models\PromoCode;
use App\Models\User;
use App\Newsletter\Subscriptions;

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
 */
final class OptOutLink
{
    public static function for(string $family, string $email): ?string
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null) {
            return null;
        }

        return match ($family) {
            EmailFamily::CUSTOMER => self::customer($email),
            EmailFamily::MARKETING => self::marketing($email),
            default => null,
        };
    }

    /**
     * Os cabecalhos da saida de um clique (RFC 8058), ou nenhum sem link.
     *
     * @return array<string, string>
     */
    public static function headers(?string $url): array
    {
        if ($url === null) {
            return [];
        }

        return [
            'List-Unsubscribe' => '<'.$url.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ];
    }

    private static function customer(string $email): ?string
    {
        $user = User::query()
            ->customers()
            ->whereRaw('lower(trim(email)) = ?', [$email])
            ->orderBy('id')
            ->first();

        return $user === null ? null : app(RepeatOffers::class)->unsubscribeUrl($user);
    }

    private static function marketing(string $email): ?string
    {
        $subscription = NewsletterSubscription::query()
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->where('email', $email)
            ->first();

        return $subscription === null ? null : app(Subscriptions::class)->unsubscribeUrl($subscription);
    }
}
