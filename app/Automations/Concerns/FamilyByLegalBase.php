<?php

namespace App\Automations\Concerns;

use App\Customers\CustomerBase;
use App\Email\EmailFamily;
use App\Models\NewsletterSubscription;
use App\Newsletter\NewsletterTopics;

/**
 * A regra D1(a) do pagamento e do carrinho abandonados: `customer` se o
 * email e de um cliente da base, senao `marketing` com uma inscricao
 * confirmada que aceita os lembretes (`NewsletterTopics::REMINDERS`), senao
 * nenhuma (a corrida fica com `no_base`, sem email). Uma inscricao v1 (so o
 * resumo mensal) nao chega.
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

    /** Como `marketing`, o tema dos lembretes; como `customer`, nenhum. */
    public function topicFor(string $family): ?string
    {
        return $family === EmailFamily::MARKETING ? NewsletterTopics::REMINDERS : null;
    }

    /** O email ja vem normalizado. */
    private function familyFor(string $email): ?string
    {
        if (CustomerBase::includes($email)) {
            return EmailFamily::CUSTOMER;
        }

        $subscription = NewsletterSubscription::query()
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->where('email', $email)
            ->first();

        return $subscription?->accepts(NewsletterTopics::REMINDERS) === true ? EmailFamily::MARKETING : null;
    }
}
