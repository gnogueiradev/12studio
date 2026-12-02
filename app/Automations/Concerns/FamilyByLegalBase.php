<?php

namespace App\Automations\Concerns;

use App\Customers\CustomerBase;
use App\Email\EmailFamily;
use App\Models\NewsletterSubscription;

/**
 * A regra D1(a) do pagamento e do carrinho abandonados: `customer` se o
 * email e de um cliente da base, senao `marketing` com uma inscricao
 * confirmada, senao nenhuma (a corrida fica com `no_base`, sem email).
 */
trait FamilyByLegalBase
{
    /**
     * As duas com que pode sair, seja qual for o template.
     *
     * @return list<string>
     */
    public function families(): array
    {
        return [EmailFamily::CUSTOMER, EmailFamily::MARKETING];
    }

    /** O email ja vem normalizado. */
    private function familyFor(string $email): ?string
    {
        if (CustomerBase::includes($email)) {
            return EmailFamily::CUSTOMER;
        }

        $subscribed = NewsletterSubscription::query()
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->where('email', $email)
            ->exists();

        return $subscribed ? EmailFamily::MARKETING : null;
    }
}
