<?php

namespace Tests\Feature\Marketing;

use App\Email\EmailFamily;
use App\Marketing\MarketingStats;
use App\Models\AutomationRun;
use App\Models\EmailLink;
use App\Models\Newsletter;
use App\Models\Order;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Os numeros das campanhas e das automacoes: quem clicou, os cliques, as
 * compras atribuidas e a receita (so das compras validas).
 */
class MarketingStatsTest extends TestCase
{
    use RefreshDatabase;

    private function outbound(Newsletter $newsletter, string $email): OutboundEmail
    {
        return OutboundEmail::factory()->create([
            'email' => $email,
            'family' => EmailFamily::MARKETING,
            'kind' => 'newsletter',
            'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'source_id' => $newsletter->id,
            'status' => OutboundEmail::STATUS_SENT,
        ]);
    }

    private function link(OutboundEmail $outbound, int $clicks): EmailLink
    {
        return EmailLink::factory()->create(['outbound_email_id' => $outbound->id, 'clicks' => $clicks]);
    }

    private function attributedOrder(string $type, int $sourceId, int $totalCents, array $state = [], ?CarbonImmutable $paidAt = null): Order
    {
        $order = Order::factory()->paid()->channel('website')->create([
            'total_cents' => $totalCents,
            'subtotal_cents' => $totalCents,
            'shipping_cents' => 0,
            ...$state,
        ]);
        $order->forceFill([
            'attribution_source_type' => $type,
            'attribution_source_id' => $sourceId,
            'paid_at' => $paidAt ?? now(),
        ])->save();

        return $order;
    }

    public function test_campaign_numbers_count_unique_clickers_clicks_orders_and_revenue(): void
    {
        $newsletter = Newsletter::factory()->create();
        $other = Newsletter::factory()->create();

        // A clicou em dois links (3 + 2 cliques); B em um; C nao clicou; D nunca teve links.
        $a = $this->outbound($newsletter, 'a@example.com');
        $this->link($a, 3);
        $this->link($a, 2);
        $b = $this->outbound($newsletter, 'b@example.com');
        $this->link($b, 1);
        $c = $this->outbound($newsletter, 'c@example.com');
        $this->link($c, 0);
        $this->outbound($newsletter, 'd@example.com');
        // De outra campanha: nao conta.
        $this->link($this->outbound($other, 'a@example.com'), 9);

        $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, $newsletter->id, 3000);
        $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, $newsletter->id, 1250);
        $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, $other->id, 7000);
        // Uma automacao com o mesmo id nao se mistura.
        $this->attributedOrder(OutboundEmail::SOURCE_AUTOMATION, $newsletter->id, 999);

        $this->assertSame(
            ['clickers' => 2, 'clicks' => 6, 'orders' => 2, 'revenue_cents' => 4250],
            MarketingStats::campaign($newsletter),
        );
        $this->assertSame(
            ['clickers' => 1, 'clicks' => 9, 'orders' => 1, 'revenue_cents' => 7000],
            MarketingStats::campaign($other),
        );
    }

    public function test_a_campaign_with_nothing_has_zeros(): void
    {
        $this->assertSame(
            ['clickers' => 0, 'clicks' => 0, 'orders' => 0, 'revenue_cents' => 0],
            MarketingStats::campaign(Newsletter::factory()->create()),
        );
    }

    public function test_a_refunded_or_cancelled_attributed_order_leaves_the_revenue(): void
    {
        $newsletter = Newsletter::factory()->create();

        $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, $newsletter->id, 2000);
        $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, $newsletter->id, 5000, ['status' => 'refunded']);
        $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, $newsletter->id, 6000, ['status' => 'cancelled']);
        $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, $newsletter->id, 4000, ['payment_status' => 'refunded']);

        $stats = MarketingStats::campaign($newsletter);

        $this->assertSame(1, $stats['orders']);
        $this->assertSame(2000, $stats['revenue_cents']);
    }

    public function test_automation_numbers_use_the_window(): void
    {
        $since = CarbonImmutable::now()->subDays(30);
        // Uma linha por email (cada passagem tem o seu): as de uma automacao.
        $make = function (string $key, string $email, ?CarbonImmutable $sentAt, int $clicks): AutomationRun {
            $run = AutomationRun::factory()->create(['automation' => $key, 'email' => 'x@example.com']);
            $outbound = OutboundEmail::factory()->create([
                'email' => $email,
                'family' => EmailFamily::CUSTOMER,
                'kind' => 'abandoned_cart',
                'source_type' => OutboundEmail::SOURCE_AUTOMATION,
                'source_id' => $run->id,
                'automation_run_id' => $run->id,
                'status' => OutboundEmail::STATUS_SENT,
                'sent_at' => $sentAt,
            ]);
            $this->link($outbound, $clicks);

            return $run;
        };

        // A mesma pessoa (escrita de duas maneiras) em dois emails: conta uma vez.
        $run = $make('abandoned_cart', 'ana@example.com', now()->subDays(2), 2);
        $make('abandoned_cart', ' Ana@Example.com ', now()->subDays(5), 1);
        $make('abandoned_cart', 'rui@example.com', now()->subDays(1), 4);
        // Fora da janela.
        $make('abandoned_cart', 'velho@example.com', now()->subDays(40), 8);
        // De outra automacao.
        $otherRun = $make('review_request', 'outro@example.com', now()->subDays(1), 7);

        $this->attributedOrder(OutboundEmail::SOURCE_AUTOMATION, $run->id, 2500, [], now()->subDays(3));
        // Paga antes da janela.
        $this->attributedOrder(OutboundEmail::SOURCE_AUTOMATION, $run->id, 9000, [], now()->subDays(45));
        // De outra automacao e de uma campanha com o mesmo id.
        $this->attributedOrder(OutboundEmail::SOURCE_AUTOMATION, $otherRun->id, 800);
        $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, $run->id, 700);

        $this->assertSame(
            ['clickers' => 2, 'clicks' => 7, 'orders' => 1, 'revenue_cents' => 2500],
            MarketingStats::automation('abandoned_cart', $since),
        );
        $this->assertSame(
            ['clickers' => 1, 'clicks' => 7, 'orders' => 1, 'revenue_cents' => 800],
            MarketingStats::automation('review_request', $since),
        );
    }

    public function test_the_list_runs_a_fixed_number_of_queries_for_all_campaigns(): void
    {
        $newsletters = Newsletter::factory()->count(6)->create();

        foreach ($newsletters as $index => $newsletter) {
            $this->link($this->outbound($newsletter, "p{$index}@example.com"), $index + 1);
            $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, $newsletter->id, 1000 * ($index + 1));
        }

        $ids = $newsletters->pluck('id')->all();
        // Um id sem nada tambem vem, a zeros.
        $ids[] = 999_999;

        DB::enableQueryLog();
        $stats = MarketingStats::campaigns($ids);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, $queries);
        $this->assertSame($ids, array_keys($stats));
        $this->assertSame(['clickers' => 1, 'clicks' => 3, 'orders' => 1, 'revenue_cents' => 3000], $stats[$newsletters[2]->id]);
        $this->assertSame(['clickers' => 0, 'clicks' => 0, 'orders' => 0, 'revenue_cents' => 0], $stats[999_999]);
        $this->assertSame([], MarketingStats::campaigns([]));
    }

    public function test_month_uses_the_lisbon_calendar_month(): void
    {
        // Em junho Lisboa esta uma hora a frente de UTC: o mes comeca a 31 de
        // maio as 23:00 UTC e acaba a 30 de junho as 22:59 UTC.
        $inJune = $this->outbound(Newsletter::factory()->create(), 'junho@example.com');
        $inJune->forceFill(['sent_at' => '2026-05-31 23:30:00'])->save();
        $this->link($inJune, 1)->forceFill(['first_clicked_at' => '2026-05-31 23:40:00', 'last_clicked_at' => '2026-06-02 10:00:00'])->save();

        $inMay = $this->outbound(Newsletter::factory()->create(), 'maio@example.com');
        $inMay->forceFill(['sent_at' => '2026-05-31 22:30:00'])->save();
        $this->link($inMay, 1)->forceFill(['first_clicked_at' => '2026-05-31 22:40:00', 'last_clicked_at' => '2026-05-31 22:40:00'])->save();

        $afterJune = $this->outbound(Newsletter::factory()->create(), 'julho@example.com');
        $afterJune->forceFill(['sent_at' => '2026-06-30 23:00:00'])->save();

        $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, 1, 2000, [], CarbonImmutable::parse('2026-06-30 22:30:00', 'UTC'));
        $this->attributedOrder(OutboundEmail::SOURCE_NEWSLETTER, 1, 9000, [], CarbonImmutable::parse('2026-06-30 23:30:00', 'UTC'));

        $june = MarketingStats::month(CarbonImmutable::parse('2026-06-01 00:00:00', 'Europe/Lisbon'));

        $this->assertSame(1, $june['sent_by_family']['marketing']);
        $this->assertSame(0, $june['sent_by_family']['customer']);
        $this->assertSame(1, $june['clickers']);
        $this->assertSame(1, $june['orders']);
        $this->assertSame(2000, $june['revenue_cents']);
        $this->assertSame(0, $june['new_subscriptions']);
        $this->assertSame(0, $june['unsubscribes']);
    }
}
