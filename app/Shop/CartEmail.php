<?php

namespace App\Shop;

use App\Models\Cart;
use App\Models\CartReminderConsent;
use App\Models\PromoCode;
use App\Models\ReminderOptOut;
use App\Stats\DailyCounter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * O email do carrinho (passo 1 do checkout) e a prova do consentimento para
 * UM lembrete do carrinho abandonado.
 *
 * O email vive EMAIL_DAYS no carrinho (expire); a prova (CartReminderConsent)
 * fica RETENTION_DAYS. Cada marcar/desmarcar da caixa e uma linha nova — so se
 * acrescenta. A equipa nunca grava. Um carrinho so experimenta PER_CART emails
 * diferentes por dia (como PromoEmailProbes): passado o teto nao grava, e quem
 * chama continua o passo sem erro.
 */
class CartEmail
{
    public const EMAIL_DAYS = 30;

    public const PER_CART = 5;

    private const TTL_SECONDS = 86400;

    /**
     * Grava o email no carrinho e trata o consentimento. Devolve false quando
     * nao gravou (equipa, email invalido ou passou o teto).
     */
    public function remember(Cart $cart, string $email, bool $wantsReminder, string $locale): bool
    {
        if (Auth::guard('web')->user()?->isStaff() === true) {
            return false;
        }

        $email = PromoCode::normalizeEmail($email);

        if ($email === null || ! $this->fits($cart->id, $email)) {
            return false;
        }

        $firstEmail = DB::transaction(function () use ($cart, $email, $wantsReminder, $locale): bool {
            $cart->refresh();

            $first = $cart->email_at === null;
            $changed = $cart->email !== $email;

            if ($first || $changed) {
                $cart->email = $email;
                $cart->email_at = CarbonImmutable::now();
            }

            $current = $cart->reminder_consent_id === null ? null : $cart->reminderConsent;

            if ($current !== null && ($changed || ! $wantsReminder)) {
                $this->record($cart, $current->email, CartReminderConsent::ACTION_WITHDRAWN, $locale);
                $cart->reminder_consent_id = null;
                $current = null;
            }

            if ($wantsReminder && ($current === null || $current->action !== CartReminderConsent::ACTION_GRANTED)) {
                $cart->reminder_consent_id = $this->record($cart, $email, CartReminderConsent::ACTION_GRANTED, $locale)->id;
                ReminderOptOut::lift($email);
            }

            $cart->save();
            $cart->unsetRelation('reminderConsent');

            return $first;
        });

        if ($firstEmail) {
            DailyCounter::bumpFunnel(DailyCounter::EMAIL);
        }

        return true;
    }

    /**
     * O consentimento em vigor, se for um `granted` deste email e o carrinho
     * ainda tiver este email.
     */
    public function consentFor(Cart $cart, string $email): ?CartReminderConsent
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null || $cart->reminder_consent_id === null || $cart->email !== $email) {
            return null;
        }

        $consent = CartReminderConsent::query()->find($cart->reminder_consent_id);

        if ($consent === null || $consent->action !== CartReminderConsent::ACTION_GRANTED || $consent->email !== $email) {
            return null;
        }

        return $consent;
    }

    /**
     * A recusa do modo `opt_out` ("Nao quero um lembrete"): uma linha
     * `withdrawn`, uma so por carrinho e email.
     */
    public function refuse(Cart $cart, string $email, string $locale): void
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null || $this->refused($cart, $email)) {
            return;
        }

        $this->record($cart, $email, CartReminderConsent::ACTION_WITHDRAWN, $locale);
    }

    /**
     * A ultima linha deste carrinho e email e `withdrawn` (nao ha um `granted`
     * depois). Um retirar depois de um dar tambem conta como recusa.
     */
    public function refused(Cart $cart, string $email): bool
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null) {
            return false;
        }

        $last = CartReminderConsent::query()
            ->where('cart_id', $cart->id)
            ->where('email', $email)
            ->orderByDesc('id')
            ->first();

        return $last?->action === CartReminderConsent::ACTION_WITHDRAWN;
    }

    /**
     * Esquece o email dos carrinhos com mais de EMAIL_DAYS. A prova fica.
     * Devolve quantos carrinhos limpou.
     */
    public function expire(CarbonImmutable $now): int
    {
        return Cart::query()
            ->whereNotNull('email_at')
            ->where('email_at', '<', $now->subDays(self::EMAIL_DAYS))
            ->update(['email' => null, 'email_at' => null, 'reminder_consent_id' => null]);
    }

    private function record(Cart $cart, string $email, string $action, string $locale): CartReminderConsent
    {
        return CartReminderConsent::query()->create([
            'cart_id' => $cart->id,
            'email' => $email,
            'text_version' => CartReminderConsent::TEXT_VERSION,
            'locale' => $locale,
            'action' => $action,
            'created_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * Regista o email na lista do carrinho e diz se ainda cabe. Um email ja
     * visto nao conta outra vez; so os ja vistos passam depois do teto.
     */
    private function fits(int $cartId, string $email): bool
    {
        // Com chave: a cache (Redis) e partilhada com outros projetos.
        $hash = hash_hmac('sha256', $email, (string) config('app.key'));
        $key = 'cart-emails:'.$cartId;

        try {
            return Cache::lock($key.':lock', 5)->block(3, function () use ($key, $hash): bool {
                /** @var list<string> $seen */
                $seen = Cache::get($key, []);

                if (in_array($hash, $seen, true)) {
                    return true;
                }

                if (count($seen) >= self::PER_CART) {
                    return false;
                }

                $seen[] = $hash;
                Cache::put($key, $seen, self::TTL_SECONDS);

                return true;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }
}
