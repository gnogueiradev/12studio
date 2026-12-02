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
 * O carrinho abandonado de quem tem sessao: um carrinho com linhas, de um
 * cliente (`carts.user_id`, que o CartService grava; nunca a equipa), em que
 * ninguem escreve ha entre 24 e 72 horas. A janela impede que ligar a
 * automacao avise carrinhos antigos.
 *
 * - so o carrinho mais recente de cada email, e nada se o cliente tem outro
 *   carrinho com linhas mexido depois deste (um carrinho ativo noutro
 *   sitio, por exemplo noutro dispositivo);
 * - nada se houve um checkout desse carrinho nas ultimas 72 horas (esse e o
 *   pagamento abandonado) ou se o cliente comprou (ou ficou a pagar no
 *   Multibanco) depois da ultima escrita;
 * - um por email a cada 14 dias, e uma vez por carrinho (a corrida e unica).
 *
 * A familia segue a regra D1(a) (`FamilyByLegalBase`). O email vai para o
 * endereco da conta, com o nome dela.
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
        return 'Um lembrete, entre 24 e 72 horas depois, a um cliente com sessão iniciada que deixou peças no carrinho sem chegar ao pagamento, com um link que volta a encher o carrinho. No máximo um a cada 14 dias a cada pessoa.';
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

        $carts = Cart::query()
            ->whereNotNull('user_id')
            ->whereBetween('updated_at', [$now->subHours(self::UNTIL_HOURS), $now->subHours(self::FROM_HOURS)])
            ->whereHas('items')
            // O dono conta se for cliente (nunca a equipa), ativo e com email.
            ->whereHas('user', fn (Builder $query) => $query->scopes('customers')
                ->whereNull('disabled_at')
                ->whereNotNull('email'))
            ->with('user')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        foreach ($carts as $cart) {
            $user = $cart->user;
            $email = $user === null ? null : PromoCode::normalizeEmail($user->email);

            if ($user === null || $email === null || isset($seen[$email])) {
                continue;
            }

            $seen[$email] = true;
            $since = $cart->updated_at ?? $now;

            if ($this->hasNewerCart($cart)
                || $this->checkedOutSince($cart, $now->subHours(self::UNTIL_HOURS))
                || $this->boughtSince($user, $email, $since)
                || $this->remindedRecently($email, $now)) {
                continue;
            }

            $candidates[] = new AutomationCandidate('cart', $cart->id, self::STEP, $email, $this->familyFor($email), $now);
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
        $user = $cart?->user;
        $since = $run->created_at ?? now();

        return $cart !== null
            && $user !== null
            && ! $user->isStaff()
            && ! $user->isDisabled()
            && PromoCode::normalizeEmail($user->email) === $run->email
            && $cart->updated_at !== null
            && $cart->updated_at->lte($since)
            && $cart->items()->exists()
            && ! $this->hasNewerCart($cart)
            && ! $this->checkedOutSince($cart, $since)
            && ! $this->boughtSince($user, $run->email, $since)
            && ! $this->refusedReminders($run->email);
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        $cart = Cart::query()->with('user')->findOrFail($run->subject_id);

        // O link de retomar fica sem lingua, como os de recuperacao: e a
        // rota que decide para que carrinho (e lingua) segue.
        return $this->inLocale(new AbandonedCartMail(
            $cart->user ?? throw new RuntimeException("O carrinho da corrida #{$run->id} ja nao tem dono."),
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
     * Outro carrinho do mesmo cliente, com linhas, mexido depois deste: o
     * cliente continua a comprar noutro sitio, este nao esta abandonado.
     */
    private function hasNewerCart(Cart $cart): bool
    {
        return Cart::query()
            ->where('user_id', $cart->user_id)
            ->whereKeyNot($cart->id)
            ->where('updated_at', '>', $cart->updated_at)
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
     * entao, paga ou ainda por pagar (no Multibanco): a compra fez-se.
     */
    private function boughtSince(User $user, string $email, DateTimeInterface $since): bool
    {
        return Order::query()
            ->where(fn (Builder $query) => $query
                ->where('user_id', $user->id)
                ->orWhereRaw('lower(trim(email)) = ?', [$email]))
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
