<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\OrderDraft;
use App\Models\OrderQuote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrderQuoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_customer_can_approve_the_snapshot_and_the_admin_can_convert_it_once(): void
    {
        Mail::fake();
        config(['app.url' => 'https://loja.test', 'stripe.enabled' => false]);
        $admin = User::factory()->admin()->create();
        $draft = $this->draft($admin);
        $link = $this->issue($admin, $draft);
        $quote = OrderQuote::query()->sole();

        $this->post(route('admin.encomendas.store'), [...$draft->payload, 'draft_id' => $draft->id])
            ->assertSessionHasErrors('quote');
        $this->assertDatabaseCount('orders', 0);

        $this->app['auth']->guard()->logout();

        $this->get($link)->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page->component('store/order-quote')
                ->where('snapshot.totalCents', 2500)
                ->where('scope', 'Acabamento mate')
                ->where('promisedOn', now()->addDays(20)->toDateString())
                ->where('status', 'pending')
                ->missing('email'));
        $this->assertNull($quote->fresh()->accepted_at);
        $this->post((string) parse_url($link, PHP_URL_PATH))->assertForbidden();

        $this->post($link)->assertRedirect();
        $accepted = $quote->fresh()->accepted_at;
        $this->assertNotNull($accepted);
        $this->post($link)->assertRedirect();
        $this->assertTrue($accepted->equalTo($quote->fresh()->accepted_at));

        $this->actingAs($admin);
        $changed = $draft->payload;
        $changed['items'][0]['unit_price'] = '15.00';
        $this->post(route('admin.encomendas.store'), [...$changed, 'draft_id' => $draft->id])
            ->assertSessionHasErrors('quote');
        $this->assertDatabaseCount('orders', 0);

        $data = [...$draft->payload, 'draft_id' => $draft->id];
        $this->post(route('admin.encomendas.store'), $data)->assertRedirect();
        $order = Order::query()->sole();
        $this->assertSame(2500, $order->total_cents);
        $this->assertSame($order->id, $quote->fresh()->order_id);
        $this->get(route('admin.encomendas.show', $order))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('approvedQuote.scope', 'Acabamento mate')
                ->where('approvedQuote.totalCents', 2500)
                ->where('operations.promisedOn', now()->addDays(20)->toDateString()));
        $this->assertDatabaseMissing('order_drafts', ['id' => $draft->id]);

        $this->post(route('admin.encomendas.store'), $data)->assertSessionHasErrors('quote');
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_another_admin_cannot_issue_the_quote_and_revoked_or_expired_links_cannot_be_approved(): void
    {
        config(['app.url' => 'https://loja.test']);
        $admin = User::factory()->admin()->create();
        $draft = $this->draft($admin);
        $other = User::factory()->admin()->create();
        $this->actingAs($other)->post(route('admin.encomendas.rascunhos.orcamento.emitir', $draft), ['days' => 14])
            ->assertNotFound();

        $old = $this->issue($admin, $draft);
        $this->delete(route('admin.encomendas.rascunhos.destroy', $draft))->assertSessionHasErrors('quote');
        $this->delete(route('admin.encomendas.rascunhos.orcamento.cancelar', $draft))->assertRedirect();
        $this->post($old)->assertRedirect();
        $this->get($old)->assertGone();
        $this->assertNull(OrderQuote::query()->sole()->accepted_at);

        $replacement = $this->issue($admin, $draft);
        $this->assertNotSame($old, $replacement);
        $this->travel(15)->days();
        // Depois da validade o link ainda abre, mas ja nao aprova.
        $this->post($replacement)->assertRedirect();
        $this->assertNull(OrderQuote::query()->latest('id')->firstOrFail()->accepted_at);
        $this->get($replacement)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('status', 'expired')->where('files', []));

        $this->travel(OrderQuote::LINK_GRACE_DAYS)->days();
        $this->get($replacement)->assertForbidden();
        $this->assertDatabaseCount('orders', 0);
    }

    private function issue(User $admin, OrderDraft $draft): string
    {
        $route = route('admin.encomendas.rascunhos.edit', $draft);

        $this->actingAs($admin)->from($route)
            ->post(route('admin.encomendas.rascunhos.orcamento.emitir', $draft), [
                'days' => 14,
                'scope' => 'Acabamento mate',
                'promised_ship_on' => now()->addDays(20)->toDateString(),
            ])
            ->assertRedirect($route)->assertSessionHasNoErrors();

        return (string) $this->get($route)->assertOk()->inertiaProps('draft.quote.url');
    }

    private function draft(User $admin): OrderDraft
    {
        return OrderDraft::query()->create([
            'created_by_user_id' => $admin->id,
            'payload' => [
                'customer_name' => 'Cliente teste',
                'email' => 'cliente@example.test',
                'sales_channel' => 'website',
                'payment_method' => 'bank_transfer',
                'payment_status' => 'pending',
                'shipping_price' => '5.00',
                'items' => [[
                    'product_name' => 'Peça por medida',
                    'unit_price' => '10.00',
                    'qty' => 2,
                    'fulfillment_mode' => 'made_to_order',
                ]],
            ],
        ]);
    }
}
