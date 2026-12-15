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
     *
     * `$wantsReminder`: true concede, false retira o consentimento em vigor,
     * null nao lhe toca (o pedido nao vale, mas tambem nao e um desmarcar; um
     * email novo retira na mesma o do anterior). `$mode` e a caixa que a
     * pagina mostrou (ReminderOffer::OPT_IN/OPT_OUT, ou nula sem caixa): fica
     * no carrinho a cada gravacao (R15).
     */
    public function remember(Cart $cart, string $email, ?bool $wantsReminder, string $locale, bool $verified = false, ?string $mode = null): bool
    {
        if (Auth::guard('web')->user()?->isStaff() === true) {
            return false;
        }

        $email = PromoCode::normalizeEmail($email);

        if ($email === null) {
            return false;
        }

        $cart->refresh();

        // O teto so conta emails novos: repetir o do carrinho (ou desmarcar a
        // caixa dele) nunca depende da cache.
        if ($cart->email !== $email && ! $this->fits($cart->id, $email)) {
            // Passado o teto nada se grava, mas desmarcar retira sempre o
            // consentimento em vigor; marcar nunca concede.
            if ($wantsReminder === false && $cart->reminder_consent_id !== null) {
                DB::transaction(function () use ($cart, $locale): void {
                    $current = $cart->reminderConsent;

                    if ($current !== null) {
                        $this->record($cart, $current->email, CartReminderConsent::ACTION_WITHDRAWN, $locale);
                    }

                    $cart->reminder_consent_id = null;
                    $this->persist($cart);
                });
            }

            return false;
        }

        $firstEmail = DB::transaction(function () use ($cart, $email, $wantsReminder, $locale, $verified, $mode): bool {
            $first = $cart->email_at === null;
            $changed = $cart->email !== $email;

            if ($first || $changed) {
                $cart->email = $email;
                $cart->email_at = CarbonImmutable::now();
            }

            $cart->reminder_mode = $mode;
            $current = $cart->reminder_consent_id === null ? null : $cart->reminderConsent;

            if ($current !== null && ($changed || $wantsReminder === false)) {
                $this->record($cart, $current->email, CartReminderConsent::ACTION_WITHDRAWN, $locale);
                $cart->reminder_consent_id = null;
                $current = null;
            }

            if ($wantsReminder === true && ($current === null || $current->action !== CartReminderConsent::ACTION_GRANTED)) {
                $cart->reminder_consent_id = $this->record($cart, $email, CartReminderConsent::ACTION_GRANTED, $locale, $verified)->id;

                // So um email provado (o da conta com sessao) levanta o "nao
                // quero mais lembretes": qualquer pessoa pode escrever o email
                // de outra no checkout.
                if ($verified) {
                    ReminderOptOut::lift($email);
                }
            }

            $this->persist($cart);
            $cart->unsetRelation('reminderConsent');

            return $first;
        });

        if ($firstEmail) {
            DailyCounter::bumpFunnel(DailyCounter::EMAIL);
        }

        return true;
    }

    /**
     * O passo 1 nao gravou (um teto, o dos codigos, a equipa...) e o email
     * submetido nao e o do carrinho: o ultimo ato da pessoa e "nao e esse
     * endereco" (R17). Retira o consentimento em vigor e, com a caixa de
     * recusa a mostra (`$refuse`), recusa o email do carrinho, para a rota
     * (b) tambem o deixar. Sem email no carrinho, ou com o mesmo, nada.
     */
    public function abandon(Cart $cart, string $email, string $locale, bool $refuse): void
    {
        $cart->refresh();
        $current = $cart->email;

        if ($current === null || PromoCode::normalizeEmail($email) === $current) {
            return;
        }

        DB::transaction(function () use ($cart, $current, $locale, $refuse): void {
            if ($cart->reminder_consent_id !== null) {
                $consent = $cart->reminderConsent;

                if ($consent !== null && $consent->action === CartReminderConsent::ACTION_GRANTED) {
                    $this->record($cart, $consent->email, CartReminderConsent::ACTION_WITHDRAWN, $locale);
                }

                $cart->reminder_consent_id = null;
                $this->persist($cart);
                $cart->unsetRelation('reminderConsent');
            }

            if ($refuse) {
                $this->refuse($cart, $current, $locale);
            }
        });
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

        // consentFor e refused nunca discordam: a recusa do email do carrinho
        // desliga o consentimento em vigor.
        if ($cart->email === $email && $cart->reminder_consent_id !== null) {
            $cart->reminder_consent_id = null;
            $this->persist($cart);
        }
    }

    /**
     * Desfaz a recusa do modo `opt_out` (a pessoa desmarcou "Nao quero um
     * lembrete"): uma linha `unrefused`, so se a ultima deste carrinho e email
     * e `withdrawn`. Nao e um consentimento: nao toca o consentimento em vigor
     * nem levanta o pedido de nao receber lembretes.
     */
    public function unrefuse(Cart $cart, string $email, string $locale): void
    {
        $email = PromoCode::normalizeEmail($email);

        if ($email === null || ! $this->refused($cart, $email)) {
            return;
        }

        $this->record($cart, $email, CartReminderConsent::ACTION_UNREFUSED, $locale);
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
        // toBase: sem tocar `updated_at`, que quer dizer "o cliente mexeu no
        // carrinho" (carrinho abandonado e limpeza dos parados).
        return Cart::query()
            ->toBase()
            ->whereNotNull('email_at')
            ->where('email_at', '<', $now->subDays(self::EMAIL_DAYS))
            ->update(['email' => null, 'email_at' => null, 'reminder_consent_id' => null, 'reminder_mode' => null]);
    }

    /** Grava o carrinho sem mexer em `updated_at` (ver expire). */
    private function persist(Cart $cart): void
    {
        $cart->timestamps = false;

        try {
            $cart->save();
        } finally {
            $cart->timestamps = true;
        }
    }

    private function record(Cart $cart, string $email, string $action, string $locale, bool $verified = false): CartReminderConsent
    {
        return CartReminderConsent::query()->create([
            'cart_id' => $cart->id,
            'email' => $email,
            'text_version' => CartReminderConsent::TEXT_VERSION,
            'locale' => $locale,
            'action' => $action,
            'verified' => $verified,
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
