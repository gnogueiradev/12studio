<?php

namespace App\Automations;

use App\Automations\Concerns\FamilyByLegalBase;
use App\Email\ReminderPermission;
use App\Mail\AbandonedPaymentMail;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PromoCode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\URL;

/**
 * O pagamento abandonado: um checkout da loja cuja sessao do Stripe expirou
 * sem pagamento, ha entre 1 e 48 horas. A janela impede que ligar a
 * automacao avise checkouts antigos; e os 48 h ficam muito antes do prune
 * dos 30 dias.
 *
 * - so o checkout mais recente de cada email (um "Pagar" repetido, ou uma
 *   compra ainda a decorrer, tira os anteriores);
 * - nada se o email ja comprou (ou ficou a pagar no Multibanco) depois dele;
 * - um por email por semana.
 *
 * A familia segue a regra D1(a): `customer` se o email e de um cliente da
 * base, senao `marketing` com uma inscricao confirmada que aceita os
 * lembretes, senao nenhuma (a corrida fica com `no_base`, sem email; num
 * checkout de visitante nem fica corrida, R16).
 * Sem nome no email: foi escrito
 * por quem comprou e pode nao ser o dono do endereco.
 */
class AbandonedPaymentAutomation extends Automation
{
    use FamilyByLegalBase;

    public const KEY = 'abandoned_payment';

    public const STEP = 1;

    /** A janela, em horas depois de a sessao expirar. */
    private const FROM_HOURS = 1;

    private const UNTIL_HOURS = 48;

    /** Um email destes por endereco neste numero de dias. */
    private const ONCE_EVERY_DAYS = 7;

    /** A validade do link para voltar ao carrinho. */
    public const LINK_DAYS = 14;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Pagamento abandonado';
    }

    public function description(): string
    {
        return 'Um lembrete, entre 1 e 48 horas depois, a quem chegou ao pagamento na loja e não o terminou, com um link que volta a encher o carrinho. No máximo um por semana a cada pessoa.';
    }

    public function templateKeys(): array
    {
        return ['abandoned_payment'];
    }

    /**
     * Uma lista (e nao um cursor): o varrimento escreve enquanto a percorre.
     * Do mais recente para o mais antigo, para que o primeiro de cada email
     * seja o que conta.
     *
     * @return list<AutomationCandidate>
     */
    public function due(CarbonImmutable $now): array
    {
        $candidates = [];
        $seen = [];

        $checkouts = Checkout::query()
            ->where('status', 'open')
            ->whereNull('order_id')
            ->whereNotNull('customer')
            ->whereBetween('expires_at', [$now->subHours(self::UNTIL_HOURS), $now->subHours(self::FROM_HOURS)])
            ->orderByDesc('id')
            ->get();

        foreach ($checkouts as $checkout) {
            $email = self::emailOf($checkout);

            if ($email === null || isset($seen[$email])) {
                continue;
            }

            $seen[$email] = true;

            if ($this->hasNewerCheckout($checkout, $email)
                || $this->boughtSince($email, $checkout->created_at ?? $now)
                || $this->remindedRecently($email, $now)) {
                continue;
            }

            $family = $this->payerFamily($checkout, $email);

            // Um checkout de visitante sem familia nem e candidato (R16): o
            // email escrito nao esta provado e nao fica 24 meses numa corrida
            // `no_base`. O de uma conta fica como estava.
            if ($checkout->user_id === null && $family === null) {
                continue;
            }

            $candidates[] = new AutomationCandidate('checkout', $checkout->id, self::STEP, $email, $family, $now);
        }

        return $candidates;
    }

    /**
     * O checkout ainda existe, aberto e sem encomenda; o email nao comecou
     * outra compra (um checkout mais recente) nem comprou desde entao; e a
     * pessoa nao tirou os lembretes (`FamilyByLegalBase`).
     */
    public function stillApplies(AutomationRun $run): bool
    {
        $checkout = Checkout::query()->find($run->subject_id);

        return $checkout !== null
            && $checkout->status === 'open'
            && $checkout->order_id === null
            && self::emailOf($checkout) !== null
            && ! $this->hasNewerCheckout($checkout, $run->email)
            && ! $this->boughtSince($run->email, $checkout->created_at ?? now())
            && ! $this->refusedReminders($run->email);
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        $checkout = Checkout::query()->findOrFail($run->subject_id);
        $family = (string) $run->family;

        // O gate acabou de confirmar a base; sem saida, o email nao sai (o
        // `reminder` leva o link proprio da corrida).
        $optOut = OptOutLink::requiredFor($run, $locale);

        // O link de voltar ao carrinho fica sem lingua: a rota segue para o
        // carrinho na lingua do checkout.
        return $this->inLocale(
            new AbandonedPaymentMail($checkout, $family, self::recoveryUrl($checkout), $optOut, OptOutLink::preferencesFor($family, $run->email, $locale)),
            $locale,
        );
    }

    /**
     * O link para voltar ao carrinho: assinado sobre o caminho (so o id do
     * checkout, nenhum dado pessoal), na rota sem idioma, com o host do
     * `APP_URL`, como o `RepeatOffers::unsubscribeUrl`.
     */
    public static function recoveryUrl(Checkout $checkout): string
    {
        return rtrim((string) config('app.url'), '/')
            .URL::temporarySignedRoute(
                'store.cart.recover-checkout',
                now()->addDays(self::LINK_DAYS),
                ['checkout' => $checkout->id],
                absolute: false,
            );
    }

    /**
     * A base de sempre (`customer`/`marketing`, pelo email do checkout) e, so
     * sem ela, o aval do lembrete do carrinho do checkout.
     */
    private function payerFamily(Checkout $checkout, string $email): ?string
    {
        $cart = $this->cartOf($checkout, $email);

        // Um lembrete so por compra, de qualquer familia: se o do carrinho
        // ja chegou (ou vai chegar) a esta pessoa, o do pagamento nao sai.
        if ($cart !== null && app(ReminderPermission::class)->alreadyReminded($email, $cart, null)) {
            return null;
        }

        return $this->familyFor($email) ?? ($cart === null ? null : $this->familyFor($email, $cart));
    }

    /**
     * O carrinho do checkout, para o aval do lembrete: so se o email do
     * checkout e o que o carrinho guarda (o `allowsForCart` volta a conferir).
     */
    private function cartOf(Checkout $checkout, string $email): ?Cart
    {
        $cart = $checkout->cart_id === null ? null : Cart::query()->find($checkout->cart_id);

        return $cart !== null && PromoCode::normalizeEmail((string) $cart->email) === $email ? $cart : null;
    }

    private static function emailOf(Checkout $checkout): ?string
    {
        $email = $checkout->customer['email'] ?? null;

        return is_string($email) ? PromoCode::normalizeEmail($email) : null;
    }

    /**
     * Ha um checkout mais recente deste email (de qualquer estado). Os
     * concluidos ja nao tem o email; esses apanha-os o `boughtSince`.
     */
    private function hasNewerCheckout(Checkout $checkout, string $email): bool
    {
        return Checkout::query()
            ->where('id', '>', $checkout->id)
            ->whereRaw("lower(trim(json_extract(customer, '$.email'))) = ?", [$email])
            ->exists();
    }

    /**
     * Uma encomenda deste email criada desde o checkout, paga ou ainda por
     * pagar (no Multibanco): a compra fez-se, por este ou por outro caminho.
     */
    private function boughtSince(string $email, DateTimeInterface $since): bool
    {
        return Order::query()
            ->whereRaw('lower(trim(email)) = ?', [$email])
            ->where('created_at', '>=', $since)
            ->where(fn (Builder $query) => $query
                ->where('payment_status', 'paid')
                ->orWhere('status', 'pending_payment'))
            ->exists();
    }

    private function remindedRecently(string $email, CarbonImmutable $now): bool
    {
        return AutomationRun::query()
            ->where('automation', self::KEY)
            ->where('email', $email)
            ->where('created_at', '>=', $now->subDays(self::ONCE_EVERY_DAYS))
            ->exists();
    }
}
