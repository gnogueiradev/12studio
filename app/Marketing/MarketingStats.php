<?php

namespace App\Marketing;

use App\Email\EmailFamily;
use App\Models\AutomationRun;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Os numeros de uma campanha ou de uma automacao: quantas pessoas clicaram,
 * quantos cliques, e as compras atribuidas (`Attribution`) com a receita.
 * Só numeros, nunca um email.
 *
 * - `clickers`: pessoas que clicaram pelo menos uma vez. Numa campanha ha um
 *   email por pessoa; numa automacao uma pessoa pode ter varios, por isso
 *   conta-se o email normalizado.
 * - `clicks`: a soma dos cliques de todos os links.
 * - `orders` e `revenue_cents`: so das compras validas (`Purchases::validOrders`),
 *   para um reembolso ou um cancelamento sair da receita.
 */
final class MarketingStats
{
    /**
     * @return array{clickers: int, clicks: int, orders: int, revenue_cents: int}
     */
    public static function campaign(Newsletter $newsletter): array
    {
        return self::campaigns([$newsletter->id])[$newsletter->id];
    }

    /**
     * Varias campanhas de uma vez: duas consultas, quantas forem. Todos os
     * ids pedidos vem na resposta, a zeros se nao tiverem nada.
     *
     * @param  list<int>  $ids
     * @return array<int, array{clickers: int, clicks: int, orders: int, revenue_cents: int}>
     */
    public static function campaigns(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        // Um email por pessoa e campanha: cada linha de saida e uma pessoa.
        $clicks = OutboundEmail::query()
            ->join('email_links', 'email_links.outbound_email_id', '=', 'outbound_emails.id')
            ->where('outbound_emails.source_type', OutboundEmail::SOURCE_NEWSLETTER)
            ->whereIn('outbound_emails.source_id', $ids)
            ->groupBy('outbound_emails.source_id')
            ->selectRaw('outbound_emails.source_id as source_id')
            ->selectRaw('count(distinct case when email_links.clicks > 0 then outbound_emails.id end) as clickers')
            ->selectRaw('coalesce(sum(email_links.clicks), 0) as clicks')
            ->get();

        $clickersById = [];
        $clicksById = [];

        foreach ($clicks as $row) {
            $clickersById[(int) $row->getAttribute('source_id')] = (int) $row->getAttribute('clickers');
            $clicksById[(int) $row->getAttribute('source_id')] = (int) $row->getAttribute('clicks');
        }

        $sales = self::attributed(OutboundEmail::SOURCE_NEWSLETTER)
            ->whereIn('attribution_source_id', $ids)
            ->groupBy('attribution_source_id')
            ->selectRaw('attribution_source_id as source_id')
            ->selectRaw('count(*) as orders')
            ->selectRaw('coalesce(sum(total_cents), 0) as revenue_cents')
            ->get();

        $ordersById = [];
        $revenueById = [];

        foreach ($sales as $row) {
            $ordersById[(int) $row->getAttribute('source_id')] = (int) $row->getAttribute('orders');
            $revenueById[(int) $row->getAttribute('source_id')] = (int) $row->getAttribute('revenue_cents');
        }

        // Todos os ids pedidos, a zeros se nao tiverem nada.
        $stats = [];

        foreach ($ids as $id) {
            $stats[$id] = [
                'clickers' => $clickersById[$id] ?? 0,
                'clicks' => $clicksById[$id] ?? 0,
                'orders' => $ordersById[$id] ?? 0,
                'revenue_cents' => $revenueById[$id] ?? 0,
            ];
        }

        return $stats;
    }

    /**
     * Uma automacao desde `$since`: os cliques dos emails enviados desde
     * entao e as compras pagas desde entao (a atribuicao e pela linha
     * `automation_runs` que enviou o email).
     *
     * @return array{clickers: int, clicks: int, orders: int, revenue_cents: int}
     */
    public static function automation(string $key, CarbonImmutable $since): array
    {
        $runs = AutomationRun::query()->where('automation', $key)->select('id');

        $clicks = OutboundEmail::query()
            ->join('email_links', 'email_links.outbound_email_id', '=', 'outbound_emails.id')
            ->where('outbound_emails.source_type', OutboundEmail::SOURCE_AUTOMATION)
            ->whereIn('outbound_emails.source_id', $runs)
            ->where('outbound_emails.sent_at', '>=', $since)
            // `email` so existe na caixa de saida: o join nao o torna ambiguo.
            ->selectRaw('count(distinct case when email_links.clicks > 0 then '.Purchases::emailExpression().' end) as clickers')
            ->selectRaw('coalesce(sum(email_links.clicks), 0) as clicks')
            ->first();

        $sales = self::attributed(OutboundEmail::SOURCE_AUTOMATION)
            ->whereIn('attribution_source_id', $runs)
            ->where('paid_at', '>=', $since)
            ->selectRaw('count(*) as orders')
            ->selectRaw('coalesce(sum(total_cents), 0) as revenue_cents')
            ->first();

        return [
            'clickers' => (int) $clicks?->getAttribute('clickers'),
            'clicks' => (int) $clicks?->getAttribute('clicks'),
            'orders' => (int) $sales?->getAttribute('orders'),
            'revenue_cents' => (int) $sales?->getAttribute('revenue_cents'),
        ];
    }

    /**
     * Os numeros de um mes de calendario em Lisboa (`email.timezone`), para o
     * painel de Marketing. O mes vai do primeiro dia de `$monthStartLisbon` ate
     * ao primeiro do seguinte, e a base de dados guarda UTC, por isso os
     * limites convertem-se.
     *
     * - `sent_by_family`: emails enviados no mes, por familia (todas, a zeros).
     * - `clickers`: pessoas (email normalizado, de qualquer origem) cujo
     *   primeiro clique num link foi neste mes.
     * - `orders` e `revenue_cents`: compras validas atribuidas (a uma campanha
     *   ou a uma automacao) pagas no mes.
     * - `new_subscriptions` e `unsubscribes`: inscricoes confirmadas e
     *   cancelamentos no mes.
     *
     * @return array{sent_by_family: array<string, int>, clickers: int, orders: int, revenue_cents: int, new_subscriptions: int, unsubscribes: int}
     */
    public static function month(CarbonImmutable $monthStartLisbon): array
    {
        $start = $monthStartLisbon->setTimezone((string) config('email.timezone'))->startOfMonth();
        $from = $start->setTimezone((string) config('app.timezone'));
        $to = $start->addMonth()->setTimezone((string) config('app.timezone'));

        $sent = OutboundEmail::query()
            ->where('status', OutboundEmail::STATUS_SENT)
            ->where('sent_at', '>=', $from)
            ->where('sent_at', '<', $to)
            ->groupBy('family')
            ->selectRaw('family, count(*) as total')
            ->pluck('total', 'family');

        $sentByFamily = [];

        foreach (EmailFamily::ALL as $family) {
            $sentByFamily[$family] = (int) ($sent[$family] ?? 0);
        }

        foreach ($sent as $family => $total) {
            $sentByFamily[(string) $family] ??= (int) $total;
        }

        $clickers = OutboundEmail::query()
            ->join('email_links', 'email_links.outbound_email_id', '=', 'outbound_emails.id')
            ->where('email_links.clicks', '>', 0)
            ->where('email_links.first_clicked_at', '>=', $from)
            ->where('email_links.first_clicked_at', '<', $to)
            ->selectRaw('count(distinct '.Purchases::emailExpression().') as clickers')
            ->first();

        $sales = Purchases::validOrders()
            ->whereNotNull('attribution_source_type')
            ->where('paid_at', '>=', $from)
            ->where('paid_at', '<', $to)
            ->selectRaw('count(*) as orders')
            ->selectRaw('coalesce(sum(total_cents), 0) as revenue_cents')
            ->first();

        return [
            'sent_by_family' => $sentByFamily,
            'clickers' => (int) $clickers?->getAttribute('clickers'),
            'orders' => (int) $sales?->getAttribute('orders'),
            'revenue_cents' => (int) $sales?->getAttribute('revenue_cents'),
            'new_subscriptions' => NewsletterSubscription::query()
                ->where('confirmed_at', '>=', $from)
                ->where('confirmed_at', '<', $to)
                ->count(),
            'unsubscribes' => NewsletterSubscription::query()
                ->where('unsubscribed_at', '>=', $from)
                ->where('unsubscribed_at', '<', $to)
                ->count(),
        ];
    }

    /**
     * As compras validas atribuidas a uma origem (`newsletter` ou `automation`).
     *
     * @return Builder<Order>
     */
    private static function attributed(string $sourceType): Builder
    {
        return Purchases::validOrders()->where('attribution_source_type', $sourceType);
    }
}
