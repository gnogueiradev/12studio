<?php

namespace Tests\Feature\Admin;

use App\Models\Address;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\CustomerLoginToken;
use App\Models\EmailSuppression;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductView;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Apagar a conta de um cliente a pedido dele (RGPD, art. 17.º): a conta, as
 * moradas e o rasto de marketing saem; as encomendas ficam, desligadas da
 * conta, ate ao `orders:anonymize` (prazo fiscal).
 */
class CustomerErasureTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->owner()->create();
    }

    /** @return TestResponse<Response> */
    private function erase(User $customer): TestResponse
    {
        return $this->actingAs($this->owner())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.clientes.erase', $customer));
    }

    public function test_a_customer_with_orders_is_erased_and_the_orders_stay(): void
    {
        $customer = User::factory()->create(['name' => 'Ana Lopes', 'email' => 'ana@exemplo.pt']);
        Address::factory()->create(['user_id' => $customer->id]);
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'customer_name' => 'Ana Lopes',
            'email' => 'ana@exemplo.pt',
        ]);
        Order::query()->whereKey($order->id)->toBase()->update(['updated_at' => '2026-01-02 10:00:00']);

        $cart = Cart::factory()->create();
        $cart->forceFill(['user_id' => $customer->id])->save();
        ProductView::query()->create([
            'user_id' => $customer->id,
            'product_id' => Product::factory()->create()->id,
            'first_viewed_at' => now(),
            'last_viewed_at' => now(),
        ]);
        CustomerLoginToken::query()->create([
            'email' => 'ana@exemplo.pt',
            'token_hash' => hash('sha256', Str::random(40)),
            'expires_at' => now()->addMinutes(20),
        ]);
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);

        $this->erase($customer)->assertRedirect(route('admin.clientes.index'));

        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
        $this->assertDatabaseMissing('addresses', ['user_id' => $customer->id]);
        $this->assertDatabaseMissing('carts', ['id' => $cart->id]);
        $this->assertDatabaseCount('product_views', 0);
        $this->assertDatabaseCount('customer_login_tokens', 0);
        $this->assertDatabaseCount('newsletter_subscriptions', 0);
        $this->assertTrue(EmailSuppression::query()->where('reason', EmailSuppression::REASON_ERASURE)->exists());

        // A encomenda fica como estava (registo fiscal), so sem a conta. O
        // prazo do `orders:anonymize` conta do updated_at: nao pode mexer.
        $order->refresh();
        $this->assertNull($order->user_id);
        $this->assertSame('Ana Lopes', $order->customer_name);
        $this->assertSame('ana@exemplo.pt', $order->email);
        $this->assertSame('2026-01-02 10:00:00', $order->updated_at?->format('Y-m-d H:i:s'));
    }

    public function test_the_checkouts_lose_their_copy_of_the_personal_data(): void
    {
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt']);
        $order = Order::factory()->create(['user_id' => $customer->id, 'email' => 'ana@exemplo.pt']);

        // O da encomenda (nunca sai pelo prune), um da conta sem encomenda e
        // um de quando comprou sem sessao, so com o email.
        $paid = Checkout::factory()->create(['order_id' => $order->id]);
        $open = Checkout::factory()->create(['user_id' => $customer->id]);
        $guest = Checkout::factory()->create([
            'customer' => ['name' => 'Ana', 'email' => ' Ana@Exemplo.pt ', 'phone' => '912345678'],
        ]);
        $other = Checkout::factory()->create([
            'customer' => ['name' => 'Rui', 'email' => 'rui@exemplo.pt'],
        ]);
        $before = $paid->updated_at?->format('Y-m-d H:i:s');

        $this->travel(5)->minutes();
        $this->erase($customer);

        foreach ([$paid, $open, $guest] as $checkout) {
            $checkout->refresh();
            $this->assertNull($checkout->customer);
            $this->assertNull($checkout->shipping_address);
        }
        $this->assertSame($before, $paid->updated_at?->format('Y-m-d H:i:s'));
        $this->assertSame('rui@exemplo.pt', $other->refresh()->customer['email'] ?? null);
    }

    public function test_a_customer_without_email_is_erased(): void
    {
        $customer = User::factory()->create(['email' => null]);
        Address::factory()->create(['user_id' => $customer->id]);
        Order::factory()->create(['user_id' => $customer->id, 'email' => null]);

        $this->erase($customer)->assertRedirect(route('admin.clientes.index'));

        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
        $this->assertDatabaseCount('email_suppressions', 0);
    }

    public function test_the_automation_runs_about_the_account_go_too(): void
    {
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt']);
        // O email da corrida pode ser outro: o da conta mudou depois.
        AutomationRun::factory()->create([
            'subject_type' => 'user',
            'subject_id' => $customer->id,
            'email' => 'antigo@exemplo.pt',
        ]);
        $other = AutomationRun::factory()->create([
            'subject_type' => 'order',
            'subject_id' => $customer->id,
            'email' => 'outra@exemplo.pt',
        ]);

        $this->erase($customer);

        $this->assertSame([$other->id], AutomationRun::query()->pluck('id')->all());
    }

    public function test_other_customers_are_untouched(): void
    {
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt']);
        $other = User::factory()->create(['email' => 'rui@exemplo.pt']);
        Address::factory()->create(['user_id' => $other->id]);
        $otherOrder = Order::factory()->create(['user_id' => $other->id, 'email' => 'rui@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);

        $this->erase($customer);

        $this->assertDatabaseHas('users', ['id' => $other->id]);
        $this->assertDatabaseHas('addresses', ['user_id' => $other->id]);
        $this->assertSame($other->id, $otherOrder->refresh()->user_id);
        $this->assertDatabaseHas('newsletter_subscriptions', ['email' => 'rui@exemplo.pt']);
    }

    public function test_staff_accounts_are_not_reachable(): void
    {
        $admin = User::factory()->admin()->create();

        $this->erase($admin)->assertNotFound();

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function test_only_the_owner_with_a_recent_password_can_erase(): void
    {
        $customer = User::factory()->create();
        $url = route('admin.clientes.erase', $customer);

        $this->delete($url)->assertRedirect('/login');

        $this->actingAs($this->owner())->delete($url)->assertRedirect(route('password.confirm'));

        $this->actingAs(User::factory()->admin()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete($url)
            ->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $customer->id]);
    }

    public function test_the_dialog_says_who_can_erase(): void
    {
        $customer = User::factory()->create();

        $this->actingAs($this->owner())
            ->get(route('admin.clientes.index', ['editar' => $customer->id]))
            ->assertInertia(fn ($page) => $page->where('editing.customer.canErase', true));

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.clientes.index', ['editar' => $customer->id]))
            ->assertInertia(fn ($page) => $page->where('editing.customer.canErase', false));
    }
}
