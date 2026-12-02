<?php

namespace App\Marketing;

use App\Automations\Automations;
use App\Models\AutomationRun;
use App\Models\Checkout;
use App\Models\EmailLink;
use App\Models\Newsletter;
use App\Models\Order;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * A que email se deve uma compra da montra: o clique mais recente num link
 * de email (`email_links`) nos 7 dias antes do pagamento. Dois caminhos:
 *
 * - o carrinho: o clique feito no browser que comprou, que o carrinho
 *   guardou e o checkout copiou no "Pagar" (`checkouts.attribution`);
 * - o mesmo email: um clique num email mandado ao endereco da encomenda,
 *   que pode ter sido noutro aparelho (o telemovel, e a compra no computador).
 *
 * Decide-se uma vez, ao passar a paga, e nao muda: um pagamento repetido ou
 * um clique depois nao a mexe. So as compras da montra (`website`, sem
 * ninguem da equipa a regista-la): as manuais, da Etsy ou da Vinted nunca.
 */
final class Attribution
{
    /** Os dias antes do pagamento em que um clique ainda conta. */
    public const WINDOW_DAYS = 7;

    /**
     * Grava na encomenda o link, e de onde veio o email (`source_type` e
     * `source_id` da caixa de saida). Chamada pelo OrderService, dentro da
     * transacao do pagamento: um erro aqui vai ao relatorio de erros (so o id
     * da encomenda e a classe, a excecao pode trazer o email) e o pagamento
     * fica. Num ponto de salvaguarda proprio, para nao deixar a transacao de
     * fora a meio.
     */
    public static function assign(Order $order): void
    {
        if (! self::eligible($order)) {
            return;
        }

        try {
            DB::transaction(fn () => self::attribute($order));
        } catch (Throwable $exception) {
            report(new RuntimeException("Atribuição da encomenda #{$order->getKey()} falhou: ".class_basename($exception)));
        }
    }

    /**
     * De onde veio a compra, para a ficha: o assunto da campanha ou o nome da
     * automacao. Null sem atribuicao ou quando a origem ja nao existe.
     */
    public static function label(Order $order): ?string
    {
        if ($order->attribution_source_id === null) {
            return null;
        }

        return match ($order->attribution_source_type) {
            OutboundEmail::SOURCE_NEWSLETTER => Newsletter::query()->find($order->attribution_source_id)?->subject,
            OutboundEmail::SOURCE_AUTOMATION => self::automationLabel($order->attribution_source_id),
            default => null,
        };
    }

    private static function eligible(Order $order): bool
    {
        return $order->sales_channel === 'website'
            && $order->created_by_user_id === null
            && $order->attribution_link_id === null
            && $order->paid_at !== null;
    }

    private static function attribute(Order $order): void
    {
        // O `eligible()` ja garantiu o `paid_at`.
        $paidAt = CarbonImmutable::instance($order->paid_at);
        $since = $paidAt->subDays(self::WINDOW_DAYS);

        $byCart = self::cartClick($order, $since, $paidAt);
        $byEmail = self::emailClick($order, $since, $paidAt);

        // O mais recente. Empatados, o do carrinho: e o mesmo browser.
        $winner = match (true) {
            $byCart === null => $byEmail,
            $byEmail === null => $byCart,
            default => $byEmail['at']->greaterThan($byCart['at']) ? $byEmail : $byCart,
        };

        if ($winner === null) {
            return;
        }

        $outbound = $winner['link']->outboundEmail;
        $values = [
            'attribution_link_id' => $winner['link']->getKey(),
            'attribution_source_type' => $outbound?->source_type,
            'attribution_source_id' => $outbound?->source_id,
        ];

        // So se ainda ninguem a atribuiu (dois avisos do Stripe ao mesmo tempo).
        $written = Order::query()->whereKey($order->getKey())->whereNull('attribution_link_id')->update($values);

        if ($written === 1) {
            $order->forceFill($values)->syncOriginalAttributes(array_keys($values));
        }
    }

    /**
     * O clique que o carrinho levou para o checkout desta encomenda, se cai
     * na janela e o link ainda existe.
     *
     * @return array{link: EmailLink, at: CarbonImmutable}|null
     */
    private static function cartClick(Order $order, CarbonImmutable $since, CarbonImmutable $paidAt): ?array
    {
        $attribution = Checkout::query()->where('order_id', $order->getKey())->first()?->attribution;
        $linkId = $attribution['link_id'] ?? null;
        $clickedAt = $attribution['clicked_at'] ?? null;

        if (! is_int($linkId) || ! is_string($clickedAt)) {
            return null;
        }

        try {
            $at = CarbonImmutable::parse($clickedAt);
        } catch (Throwable) {
            return null;
        }

        if ($at->lessThan($since) || $at->greaterThan($paidAt)) {
            return null;
        }

        $link = EmailLink::query()->find($linkId);

        return $link === null ? null : ['link' => $link, 'at' => $at];
    }

    /**
     * O link clicado mais recentemente, na janela, num email mandado ao
     * endereco da encomenda. O email normaliza-se como nos contactos
     * (Purchases::emailExpression(), aqui com o prefixo da tabela).
     *
     * @return array{link: EmailLink, at: CarbonImmutable}|null
     */
    private static function emailClick(Order $order, CarbonImmutable $since, CarbonImmutable $paidAt): ?array
    {
        if ($order->email === null || trim($order->email) === '') {
            return null;
        }

        $link = EmailLink::query()
            ->select('email_links.*')
            ->join('outbound_emails', 'outbound_emails.id', '=', 'email_links.outbound_email_id')
            ->whereRaw('lower(trim(outbound_emails.email)) = lower(trim(?))', [$order->email])
            ->whereBetween('email_links.last_clicked_at', [$since, $paidAt])
            ->orderByDesc('email_links.last_clicked_at')
            ->orderByDesc('email_links.id')
            ->first();

        if ($link === null || $link->last_clicked_at === null) {
            return null;
        }

        return ['link' => $link, 'at' => CarbonImmutable::instance($link->last_clicked_at)];
    }

    private static function automationLabel(int $runId): ?string
    {
        $key = AutomationRun::query()->whereKey($runId)->value('automation');

        if (! is_string($key)) {
            return null;
        }

        // Uma automacao que saiu do codigo: sem nome, sem erro.
        $automations = app(Automations::class)->all();

        return isset($automations[$key]) ? $automations[$key]->label() : null;
    }
}
