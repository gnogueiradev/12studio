<?php

namespace App\Automations;

use App\Automations\Concerns\FamilyByLegalBase;
use App\Email\Locale\ProductNames;
use App\Mail\AbandonedCartMail;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Shop\CartQuoter;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * O carrinho abandonado: um carrinho com linhas, de um cliente
 * (`carts.user_id`, que o CartService grava; nunca a equipa) ou de um
 * visitante que deu o email no finalizar (`carts.email`, sem `user_id`), em
 * que ninguem escreve ha entre 24 e 72 horas. A janela impede que ligar a
 * automacao avise carrinhos antigos. Num visitante, a ultima escrita e a
 * mais tardia entre `updated_at` e `email_at` (gravar o email nao mexe em
 * `updated_at`).
 *
 * - so o carrinho mais recente de cada email (entre clientes e visitantes),
 *   e nada se o cliente tem outro carrinho com linhas mexido depois deste
 *   (um carrinho ativo noutro sitio, por exemplo noutro dispositivo), ou se
 *   o email do visitante esta noutro carrinho mais recente;
 * - nada se houve um checkout desse carrinho nas ultimas 72 horas (esse e o
 *   pagamento abandonado) ou se o cliente comprou (ou ficou a pagar no
 *   Multibanco) depois da ultima escrita;
 * - um por email a cada 14 dias, e uma vez por carrinho (a corrida e unica).
 *
 * A familia segue a regra D1(a) (`FamilyByLegalBase`); um visitante sem base
 * so recebe como `reminder`, com o aval do carrinho, e sem ele nem fica
 * corrida (R16). O email vai para o
 * endereco da conta, com o nome dela; o do visitante, sem nome.
 */
class AbandonedCartAutomation extends Automation
{
    use FamilyByLegalBase;

    public const KEY = 'abandoned_cart';

    public const STEP = 1;

    /** A janela, em horas desde a ultima escrita no carrinho. */
    private const FROM_HOURS = 24;

    private const UNTIL_HOURS = 72;

    /** Um email destes por endereco neste numero de dias. */
    private const ONCE_EVERY_DAYS = 14;

    /** A validade do link para retomar o carrinho. */
    public const LINK_DAYS = 14;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Carrinho abandonado';
    }

    public function description(): string
    {
        return 'Um lembrete, entre 24 e 72 horas depois, a um cliente com sessão iniciada, ou a um visitante que marcou a caixa no finalizar, que deixou peças no carrinho sem chegar ao pagamento, com um link que volta a encher o carrinho. No máximo um a cada 14 dias a cada pessoa.';
    }

    public function templateKeys(): array
    {
        return ['abandoned_cart'];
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
        $from = $now->subHours(self::UNTIL_HOURS);
        $until = $now->subHours(self::FROM_HOURS);

        $carts = Cart::query()
            ->where(fn (Builder $query) => $query
                // Um cliente: a ultima escrita no carrinho.
                ->where(fn (Builder $customer) => $customer
                    ->whereNotNull('user_id')
                    ->whereBetween('updated_at', [$from, $until])
                    // O dono conta se for cliente (nunca a equipa), ativo e com email.
                    ->whereHas('user', fn (Builder $owner) => $owner->scopes('customers')
                        ->whereNull('disabled_at')
                        ->whereNotNull('email')))
                // Um visitante com email: a mais tardia entre a escrita e o
                // email (sem MAX/GREATEST, que mudam de motor para motor).
                ->orWhere(fn (Builder $guest) => $guest
                    ->whereNull('user_id')
                    ->whereNotNull('email')
                    ->where('updated_at', '<=', $until)
                    ->where('email_at', '<=', $until)
                    ->where(fn (Builder $latest) => $latest
                        ->where('updated_at', '>=', $from)
                        ->orWhere('email_at', '>=', $from))))
            ->whereHas('items')
            ->with('user')
            ->get()
            // Os de conta primeiro (nunca um visitante lhes tira o email), e
            // do mais recente para o mais antigo dentro de cada tipo.
            ->sortBy([fn (Cart $a, Cart $b): int => ($a->user_id === null) <=> ($b->user_id === null),
                fn (Cart $a, Cart $b): int => $this->lastWrite($b)->getTimestamp() <=> $this->lastWrite($a)->getTimestamp(), fn (Cart $a, Cart $b): int => $b->id <=> $a->id]);

        foreach ($carts as $cart) {
            $user = $cart->user;
            $email = $cart->user_id === null
                ? PromoCode::normalizeEmail((string) $cart->email)
                : ($user === null ? null : PromoCode::normalizeEmail($user->email));

            if (($cart->user_id !== null && $user === null) || $email === null || isset($seen[$email])) {
                continue;
            }

            $seen[$email] = true;
            $since = $this->lastWrite($cart);

            if ($this->hasNewerCartFor($cart, $email)
                || $this->checkedOutSince($cart, $from)
                || $this->boughtSince($user, $email, $since)
                || $this->remindedRecently($email, $now)) {
                continue;
            }

            $family = $this->familyFor($email, $cart);

            // Um visitante sem familia nem e candidato (R16): a corrida `no_base`
            // guardava 24 meses um email que nao esta provado (pode ser de um
            // estranho), e o "um a cada 14 dias" tirava o lembrete do carrinho
            // da conta de quem e dono dele.
            if ($cart->user_id === null && $family === null) {
                continue;
            }

            $candidates[] = new AutomationCandidate('cart', $cart->id, self::STEP, $email, $family, $now);
        }

        return $candidates;
    }

    /**
     * O carrinho ainda existe, com linhas, do mesmo dono (o email da conta e
     * o da corrida, conta ativa) e intocado desde a corrida; o cliente nao
     * tem outro carrinho com linhas mais recente; desde a corrida nao houve
     * checkout dele nem compra; e a pessoa nao tirou os lembretes
     * (`FamilyByLegalBase`).
     */
    public function stillApplies(AutomationRun $run): bool
    {
        $cart = Cart::query()->with('user')->find($run->subject_id);
        $since = $run->created_at ?? now();

        if ($cart === null || ! $this->untouchedSince($cart, $since) || ! $cart->items()->exists()) {
            return false;
        }

        // Um visitante: o email do carrinho e ainda o da corrida (o de um
        // carrinho que expirou ou foi corrigido ja nao e deste destinatario).
        if ($cart->user_id === null) {
            return PromoCode::normalizeEmail((string) $cart->email) === $run->email
                && ! $this->hasNewerCartFor($cart, $run->email)
                && ! $this->checkedOutSince($cart, $since)
                && ! $this->boughtSince(null, $run->email, $since)
                && ! $this->isStaffEmail($run->email)
                && ! $this->refusedReminders($run->email);
        }

        $user = $cart->user;

        return $user !== null
            && ! $user->isStaff()
            && ! $user->isDisabled()
            && PromoCode::normalizeEmail($user->email) === $run->email
            && ! $this->hasNewerCartFor($cart, $run->email)
            && ! $this->checkedOutSince($cart, $since)
            && ! $this->boughtSince($user, $run->email, $since)
            && ! $this->refusedReminders($run->email);
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        $cart = Cart::query()->with('user')->findOrFail($run->subject_id);

        // Um visitante vai sem nome; um carrinho de cliente sem dono ja nao sai.
        if ($cart->user_id !== null && $cart->user === null) {
            throw new RuntimeException("O carrinho da corrida #{$run->id} ja nao tem dono.");
        }

        // O link de retomar fica sem lingua, como os de recuperacao: e a
        // rota que decide para que carrinho (e lingua) segue.
        return $this->inLocale(new AbandonedCartMail(
            $cart->user,
            self::itemsOf($cart, $locale),
            (string) $run->family,
            self::recoveryUrl($cart),
            OptOutLink::requiredFor($run, $locale),
            OptOutLink::preferencesFor((string) $run->family, $run->email, $locale),
        ), $locale);
    }

    /**
     * O link para retomar o carrinho: assinado sobre o caminho (so o id do
     * carrinho; nunca o token, que e o segredo do cookie, nem dados
     * pessoais), na rota sem idioma, com o host do `APP_URL`, em qualquer
     * lingua do email.
     */
    public static function recoveryUrl(Cart $cart): string
    {
        return rtrim((string) config('app.url'), '/')
            .URL::temporarySignedRoute(
                'store.cart.recover-cart',
                now()->addDays(self::LINK_DAYS),
                ['cart' => $cart->id],
                absolute: false,
            );
    }

    /**
     * As linhas do carrinho, so o que se ve: nome, variante e quantidade
     * (sem precos, que podem mudar), com os nomes dos produtos na lingua do
     * email (sem ela, a de omissao). As variantes ficam em portugues.
     *
     * @return list<array{name: string, label: string|null, qty: int}>
     */
    public static function itemsOf(Cart $cart, ?string $locale = null): array
    {
        $locale ??= (string) config('locales.default');
        $items = [];

        foreach ($cart->items()->with(['variant.product', 'variant.color', 'variant.material'])->get() as $item) {
            $items[] = [
                'name' => ProductNames::of($item->variant->product, $locale),
                'label' => CartQuoter::variantLabel($item->variant),
                'qty' => $item->qty,
            ];
        }

        return $items;
    }

    /**
     * A ultima escrita: a `updated_at` do carrinho e, num visitante, a mais
     * tardia entre ela e o momento em que deu o email.
     */
    private function lastWrite(Cart $cart): CarbonImmutable
    {
        $last = CarbonImmutable::instance($cart->updated_at ?? now());

        if ($cart->user_id === null && $cart->email_at !== null && $cart->email_at->greaterThan($last)) {
            return CarbonImmutable::instance($cart->email_at);
        }

        return $last;
    }

    /** Ninguem escreveu no carrinho depois de `$since`. */
    private function untouchedSince(Cart $cart, DateTimeInterface $since): bool
    {
        return $cart->updated_at !== null && $cart->updated_at->lte($since);
    }

    /**
     * Outro carrinho com linhas, mexido depois deste: o cliente continua a
     * comprar noutro sitio, ou o visitante deu o mesmo email noutro carrinho
     * mais recente. Este nao esta abandonado.
     */
    private function hasNewerCartFor(Cart $cart, string $email): bool
    {
        if ($cart->user_id !== null) {
            return $this->hasNewerCart($cart);
        }

        return $this->hasNewerCartForEmail($cart, $email);
    }

    private function hasNewerCart(Cart $cart): bool
    {
        return Cart::query()
            ->where('user_id', $cart->user_id)
            ->whereKeyNot($cart->id)
            ->where('updated_at', '>', $cart->updated_at)
            ->whereHas('items')
            ->exists();
    }

    /** Outro carrinho (de visitante) com este email e linhas, mexido depois deste. */
    private function hasNewerCartForEmail(Cart $cart, string $email): bool
    {
        $last = $this->lastWrite($cart);

        return Cart::query()
            ->whereKeyNot($cart->id)
            ->where(fn (Builder $query) => $query
                // Outro de visitante com este email, ou de uma conta com ele.
                ->where(fn (Builder $guest) => $guest->whereNull('user_id')
                    ->whereRaw('lower(trim(email)) = ?', [$email])
                    ->where(fn (Builder $later) => $later->where('updated_at', '>', $last)->orWhere('email_at', '>', $last)))
                ->orWhere(fn (Builder $account) => $account->whereNotNull('user_id')
                    ->where('updated_at', '>', $last)
                    ->whereHas('user', fn (Builder $owner) => $owner->whereRaw('lower(trim(email)) = ?', [$email]))))
            ->whereHas('items')
            ->exists();
    }

    /** Um checkout deste carrinho criado desde entao: esse e o pagamento abandonado. */
    private function checkedOutSince(Cart $cart, DateTimeInterface $since): bool
    {
        return Checkout::query()
            ->where('cart_id', $cart->id)
            ->where('created_at', '>=', $since)
            ->exists();
    }

    /**
     * Uma encomenda do cliente (pela conta ou pelo email) criada desde
     * entao, paga ou ainda por pagar (no Multibanco): a compra fez-se. Um
     * visitante so tem o email.
     */
    private function boughtSince(?User $user, string $email, DateTimeInterface $since): bool
    {
        return Order::query()
            ->where(fn (Builder $query) => $user === null
                ? $query->whereRaw('lower(trim(email)) = ?', [$email])
                : $query->where('user_id', $user->id)->orWhereRaw('lower(trim(email)) = ?', [$email]))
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
