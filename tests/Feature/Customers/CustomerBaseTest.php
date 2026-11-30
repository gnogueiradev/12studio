<?php

namespace Tests\Feature\Customers;

use App\Customers\CustomerBase;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A base do "cliente" (Lei 41/2004, art. 13.º-A n.º 3): quem comprou no
 * checkout da loja com a caixa "nao quero ofertas" por marcar, e nao recusou.
 */
class CustomerBaseTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $order
     */
    private function purchase(?User $user = null, ?bool $optOut = false, bool $withCheckout = true, array $order = []): User
    {
        $user ??= User::factory()->create();

        $created = Order::factory()->paid()->channel('website')->create([
            'user_id' => $user->id,
            'email' => $user->email,
            'status' => 'shipped',
            ...$order,
        ]);

        if ($withCheckout) {
            Checkout::factory()->create([
                'user_id' => $user->id,
                'order_id' => $created->id,
                'status' => 'completed',
                'marketing_opt_out' => $optOut,
            ]);
        }

        return $user;
    }

    public function test_a_store_purchase_without_the_box_counts(): void
    {
        $user = $this->purchase();

        $this->assertSame([$user->id], CustomerBase::users()->pluck('users.id')->all());
        $this->assertTrue(CustomerBase::includes($user->email));
    }

    public function test_backoffice_and_payment_link_orders_do_not_count(): void
    {
        $user = $this->purchase(withCheckout: false);

        $this->assertSame(0, CustomerBase::users()->count());
        $this->assertFalse(CustomerBase::includes($user->email));
    }

    public function test_a_checkout_from_before_the_box_does_not_count(): void
    {
        $user = $this->purchase(optOut: null);

        $this->assertSame(0, CustomerBase::users()->count());
        $this->assertFalse(CustomerBase::includes($user->email));
    }

    public function test_a_ticked_box_does_not_count(): void
    {
        $user = $this->purchase(optOut: true);

        $this->assertFalse(CustomerBase::includes($user->email));
    }

    public function test_an_opt_out_or_a_staff_account_does_not_count(): void
    {
        $refused = $this->purchase();
        $refused->forceFill(['marketing_opt_out_at' => now()])->save();

        $staff = $this->purchase();
        $staff->forceFill(['staff_role' => User::ROLE_PRODUCTION])->save();

        $this->assertSame(0, CustomerBase::users()->count());
        $this->assertFalse(CustomerBase::includes($refused->email));
        $this->assertFalse(CustomerBase::includes($staff->email));
    }

    public function test_cancelled_and_refunded_orders_do_not_count(): void
    {
        $cancelled = $this->purchase(order: ['status' => 'cancelled']);
        $refunded = $this->purchase(order: ['status' => 'refunded', 'payment_status' => 'refunded']);
        $unpaid = $this->purchase(order: ['payment_status' => 'pending']);

        $this->assertSame(0, CustomerBase::users()->count());
        $this->assertFalse(CustomerBase::includes($cancelled->email));
        $this->assertFalse(CustomerBase::includes($refunded->email));
        $this->assertFalse(CustomerBase::includes($unpaid->email));
    }

    public function test_one_qualifying_order_is_enough_and_the_user_is_listed_once(): void
    {
        $user = $this->purchase(order: ['status' => 'cancelled']);
        $this->purchase($user);
        $this->purchase($user);

        $this->assertSame([$user->id], CustomerBase::users()->pluck('users.id')->all());
    }

    public function test_includes_ignores_case_and_spaces(): void
    {
        $user = $this->purchase();

        $this->assertTrue(CustomerBase::includes('  '.strtoupper($user->email).' '));
        $this->assertFalse(CustomerBase::includes('outro@exemplo.pt'));
        $this->assertFalse(CustomerBase::includes('   '));
    }
}
