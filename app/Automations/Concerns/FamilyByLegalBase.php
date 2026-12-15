<?php

namespace App\Automations\Concerns;

use App\Customers\CustomerBase;
use App\Email\EmailFamily;
use App\Email\ReminderPermission;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\ReminderOptOut;
use App\Models\User;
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
 *
 * Quem recusou as ofertas, ou pediu "nao quero mais lembretes", nao recebe
 * nada. Um carrinho de visitante (sem `user_id`) nunca vai como `customer` nem
 * `marketing`: o email nao esta provado, qualquer pessoa o escreve no
 * finalizar. So sai como `reminder`. Sem base, um carrinho com o aval do lembrete unico
 * (`ReminderPermission::allowsForCart`: a caixa marcada, ou o interruptor)
 * sai como `reminder`, so por esse carrinho.
 */
trait FamilyByLegalBase
{
    /**
     * As tres com que pode sair, seja qual for o template.
     *
     * @return list<string>
     */
    public function families(): array
    {
        return [EmailFamily::CUSTOMER, EmailFamily::MARKETING, EmailFamily::REMINDER];
    }

    /** Como `marketing`, o tema dos lembretes; como `customer`, nenhum. */
    public function topicFor(string $family): ?string
    {
        return $family === EmailFamily::MARKETING ? NewsletterTopics::REMINDERS : null;
    }

    /**
     * O email ja vem normalizado. Com o carrinho do sujeito (o do carrinho
     * abandonado, ou o do checkout) pode sair como `reminder`.
     */
    private function familyFor(string $email, ?Cart $cart = null): ?string
    {
        $subscription = $this->confirmedSubscription($email);

        if ($subscription !== null && $this->untickedReminders($subscription)) {
            return null;
        }

        if ($this->refusedOffers($email) || ReminderOptOut::blocks($email)) {
            return null;
        }

        $guest = $cart !== null && $cart->user_id === null;

        if (! $guest && CustomerBase::includes($email)) {
            return EmailFamily::CUSTOMER;
        }

        if (! $guest && $subscription?->accepts(NewsletterTopics::REMINDERS) === true) {
            return EmailFamily::MARKETING;
        }

        // O carrinho decide sozinho: sem ele nao ha lembrete (nunca
        // `allows($email, null)`, que recusa sempre). A equipa nunca.
        if ($cart !== null && ! $this->isStaffEmail($email) && app(ReminderPermission::class)->allowsForCart($email, $cart)) {
            return EmailFamily::REMINDER;
        }

        return null;
    }

    /** O email e de alguem da equipa (admin ou producao). */
    private function isStaffEmail(string $email): bool
    {
        return User::query()
            ->whereRaw('lower(trim(email)) = ?', [$email])
            ->where(fn ($query) => $query->where('is_admin', true)->orWhereNotNull('staff_role'))
            ->exists();
    }

    /**
     * Recusou as ofertas: a conta com este email (`marketing_opt_out_at`), ou
     * qualquer checkout anterior deste email (`marketing_opt_out`). Um
     * checkout mais recente sem a caixa nao apaga uma recusa de antes.
     */
    private function refusedOffers(string $email): bool
    {
        $accounts = User::query()->whereRaw('lower(trim(email)) = ?', [$email]);

        if ((clone $accounts)->whereNotNull('marketing_opt_out_at')->exists()) {
            return true;
        }

        return Checkout::query()
            ->where(fn ($query) => $query
                ->whereRaw("lower(trim(json_extract(customer, '$.email'))) = ?", [$email])
                ->orWhereIn('user_id', $accounts->select('id')))
            ->where('marketing_opt_out', true)
            ->exists();
    }

    /**
     * Na hora de sair: a pessoa tirou os lembretes depois de a corrida ser
     * agendada, ou pediu "nao quero mais lembretes" (`ReminderOptOut`), seja
     * qual for a familia. O email ja vem normalizado.
     */
    private function refusedReminders(string $email): bool
    {
        if (ReminderOptOut::blocks($email)) {
            return true;
        }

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
