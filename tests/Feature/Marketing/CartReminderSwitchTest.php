<?php

namespace Tests\Feature\Marketing;

use App\Marketing\CartReminderSwitch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * O interruptor "Lembrete a quem nao recusou": nasce desligado, so o dono o
 * muda (com a palavra-passe confirmada) e o painel de Marketing mostra o estado.
 */
class CartReminderSwitchTest extends TestCase
{
    use RefreshDatabase;

    private function confirmed(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    }

    public function test_nasce_desligado(): void
    {
        $this->assertFalse(app(CartReminderSwitch::class)->enabled());

        $this->confirmed(User::factory()->owner()->create())
            ->get(route('admin.marketing.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('cartReminderWithoutConsent', false));
    }

    public function test_so_o_dono_muda_e_pede_a_palavra_passe(): void
    {
        $switch = app(CartReminderSwitch::class);

        $this->actingAs(User::factory()->owner()->create())
            ->post(route('admin.marketing.cart-reminder'), ['enabled' => true])
            ->assertRedirect(route('password.confirm'));
        $this->assertFalse($switch->enabled());

        $this->confirmed(User::factory()->admin()->create())
            ->post(route('admin.marketing.cart-reminder'), ['enabled' => true])
            ->assertForbidden();
        $this->assertFalse($switch->enabled());

        $owner = User::factory()->owner()->create();
        $this->confirmed($owner)
            ->post(route('admin.marketing.cart-reminder'), ['enabled' => true])
            ->assertRedirect(route('admin.marketing.dashboard'));
        $this->assertTrue($switch->enabled());

        $this->confirmed($owner)
            ->get(route('admin.marketing.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('cartReminderWithoutConsent', true)
                ->where('canToggle', true));

        $this->confirmed($owner)
            ->post(route('admin.marketing.cart-reminder'), ['enabled' => false])
            ->assertRedirect(route('admin.marketing.dashboard'));
        $this->assertFalse($switch->enabled());

        $this->confirmed($owner)
            ->post(route('admin.marketing.cart-reminder'), [])
            ->assertSessionHasErrors('enabled');
    }
}
