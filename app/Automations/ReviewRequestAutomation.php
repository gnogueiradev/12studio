<?php

namespace App\Automations;

use App\Automations\Concerns\ShippedOrders;
use App\Mail\ReviewRequestMail;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\PromoCode;
use App\Store\VerifiedReviews;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Mail\Mailable;
use Illuminate\Validation\ValidationException;

/**
 * Os produtos do catálogo recebem um link assinado após a entrega registada.
 * As restantes, e as que ficam em "enviada" sem entrega registada, usam o
 * link externo configurado ou uma resposta ao email, com a janela de
 * expedição anterior. Mantém as preferências de
 * ofertas e a cadência de um convite por email a cada 90 dias.
 */
class ReviewRequestAutomation extends Automation
{
    use ShippedOrders;

    public const KEY = 'review_request';

    /** A janela, em dias depois do envio. */
    private const FROM_DAYS = 10;

    private const UNTIL_DAYS = 14;

    /** Um pedido destes por endereco neste numero de dias. */
    private const ONCE_EVERY_DAYS = 90;

    public const URL_MAX = 500;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Pedido de opinião';
    }

    public function description(): string
    {
        return 'Pede uma avaliação verificada entre 2 e 7 dias após a entrega registada. Sem produtos do catálogo ou sem entrega registada, pede uma opinião entre 10 e 14 dias após o envio. Respeita a recusa de ofertas e o limite de um convite a cada 90 dias.';
    }

    public function templateKeys(): array
    {
        return ['review_request'];
    }

    /** @return list<AutomationCandidate> */
    public function due(CarbonImmutable $now): array
    {
        $catalog = fn (Builder $product) => $product->whereNull('products.deleted_at');
        $delivered = $this->followUpOrders()->where('status', 'delivered')
            ->whereBetween('delivered_at', [$now->subDays(7), $now->subDays(2)])
            ->whereHas('items.variant.product', $catalog)
            ->orderBy('delivered_at')->orderBy('id')->get();

        // Sem produto de catálogo, ou sem entrega registada, fica o convite pela
        // janela do envio, com resposta ou link externo. A entrega so se regista
        // a mao: uma encomenda que fica em "enviada" nao pode ficar sem convite.
        $legacy = $this->followUpOrders()
            ->whereBetween('shipped_at', [$now->subDays(self::UNTIL_DAYS), $now->subDays(self::FROM_DAYS)])
            ->where(fn (Builder $order) => $order->whereDoesntHave('items.variant.product', $catalog)
                ->orWhere('status', 'shipped'))
            ->orderBy('shipped_at')->orderBy('id')->get();

        return $this->followUpCandidates([...$delivered, ...$legacy], $now, $now->subDays(self::ONCE_EVERY_DAYS));
    }

    public function stillApplies(AutomationRun $run): bool
    {
        $order = Order::query()->find($run->subject_id);
        if ($order === null || ! $order->isPaid() || in_array($order->status, ['cancelled', 'refunded'], true)
            || PromoCode::normalizeEmail($order->email) !== $run->email) {
            return false;
        }

        // Sem entrega registada, o convite segue sem o link verificado.
        return ! VerifiedReviews::products($order)->exists()
            || ! VerifiedReviews::canReview($order)
            || VerifiedReviews::remaining($order)->exists();
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        $order = Order::query()->findOrFail($run->subject_id);

        return $this->inLocale(new ReviewRequestMail(
            $order,
            OptOutLink::requiredFor($run, $locale),
            VerifiedReviews::link($order, $locale),
        ), $locale);
    }

    /**
     * O link das opinioes, como se grava: vazio e `null`; senao um `https://`
     * valido, com host, ate 500 caracteres. O backoffice e o MCP usam-no ao
     * gravar.
     *
     * @throws ValidationException com o erro no campo `url`
     */
    public static function validateUrl(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return null;
        }

        if (mb_strlen($url) > self::URL_MAX) {
            throw ValidationException::withMessages(['url' => 'O link tem no máximo '.self::URL_MAX.' caracteres.']);
        }

        $valid = filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && (string) parse_url($url, PHP_URL_HOST) !== '';

        if (! $valid) {
            throw ValidationException::withMessages(['url' => 'O link tem de ser um endereço completo que comece por https://.']);
        }

        return $url;
    }

    /**
     * Valida e grava o link (vazio apaga-o), sem tocar nas outras definicoes.
     *
     * @throws ValidationException
     */
    public static function saveUrl(?string $url): void
    {
        $automations = app(Automations::class);

        $automations->saveSettings(self::KEY, [
            ...$automations->settings(self::KEY),
            'url' => self::validateUrl($url),
        ]);
    }

    /** O link gravado, se ainda for valido (o que saiu de outra via nao chega ao email). */
    public static function reviewUrl(): ?string
    {
        $url = app(Automations::class)->settings(self::KEY)['url'] ?? null;

        if (! is_string($url)) {
            return null;
        }

        try {
            return self::validateUrl($url);
        } catch (ValidationException) {
            return null;
        }
    }
}
