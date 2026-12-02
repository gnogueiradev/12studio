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
 *
 * Antes de tudo, quem tirou os lembretes: uma inscricao confirmada com os
 * temas escolhidos (v2, `topics` gravado) e sem `reminders` nao recebe nada,
 * nem como cliente da base. Uma v1 (sem `topics`) e quem nao tem inscricao
 * ficam como estavam. Na hora de sair, o `stillApplies` volta a perguntar
 * (`refusedReminders`).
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
        $subscription = $this->confirmedSubscription($email);

        if ($subscription !== null && $this->untickedReminders($subscription)) {
            return null;
        }

        if (CustomerBase::includes($email)) {
            return EmailFamily::CUSTOMER;
        }

        return $subscription?->accepts(NewsletterTopics::REMINDERS) === true ? EmailFamily::MARKETING : null;
    }

    /**
     * Na hora de sair: a pessoa tirou os lembretes depois de a corrida ser
     * agendada. O email ja vem normalizado.
     */
    private function refusedReminders(string $email): bool
    {
        $subscription = $this->confirmedSubscription($email);

        return $subscription !== null && $this->untickedReminders($subscription);
    }

    private function confirmedSubscription(string $email): ?NewsletterSubscription
    {
        return NewsletterSubscription::query()
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->where('email', $email)
            ->first();
    }

    /** Temas escolhidos (nao nulos, v2) e sem os lembretes. */
    private function untickedReminders(NewsletterSubscription $subscription): bool
    {
        return $subscription->topics !== null && ! $subscription->accepts(NewsletterTopics::REMINDERS);
    }
}
