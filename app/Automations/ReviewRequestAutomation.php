<?php

namespace App\Automations;

use App\Automations\Concerns\ShippedOrders;
use App\Mail\ReviewRequestMail;
use App\Models\AutomationRun;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Validation\ValidationException;

/**
 * O pedido de opiniao: entre 10 e 14 dias depois do envio. Uma vez por email
 * a cada 90 dias.
 *
 * A definicao `url` (opcional): o link onde se deixa a opiniao (o Google, por
 * exemplo). Com ele, o email leva o botao "Deixar a minha opiniao"; sem ele,
 * a linha fixa "Basta responder a este email." Le-se na hora de sair.
 * Nunca ha premio por opinar.
 *
 * Familia `customer`, com a saida das ofertas.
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
        return 'Um pedido de opinião, entre 10 e 14 dias depois do envio, a quem comprou na loja sem recusar ofertas. No máximo um a cada 90 dias a cada pessoa, e nunca com prémio.';
    }

    public function templateKeys(): array
    {
        return ['review_request'];
    }

    /** @return list<AutomationCandidate> */
    public function due(CarbonImmutable $now): array
    {
        return $this->shippedCandidates($now, $now->subDays(self::UNTIL_DAYS), $now->subDays(self::FROM_DAYS), $now->subDays(self::ONCE_EVERY_DAYS));
    }

    public function stillApplies(AutomationRun $run): bool
    {
        return $this->orderStillPaid($run);
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        return $this->inLocale(new ReviewRequestMail(Order::query()->findOrFail($run->subject_id), OptOutLink::requiredFor($run, $locale)), $locale);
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
