<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed()
    {
        $user = User::factory()->admin()->create();

        $response = $this
            ->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('profile.edit'));

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated()
    {
        // So o dono muda o seu email no perfil (ver o StaffEmailChangeTest).
        $user = User::factory()->owner()->create();

        $response = $this
            ->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged()
    {
        $user = User::factory()->admin()->create();

        $response = $this
            ->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    /**
     * Revisao de seguranca de 2026-12-10: qualquer conta da equipa (ate o
     * dono) apagava-se a si propria de vez, e levava os rascunhos de
     * encomenda. Contas da equipa desativam-se, pelo dono.
     */
    public function test_staff_cannot_delete_their_own_account()
    {
        foreach ([User::factory()->admin()->create(), User::factory()->production()->create(), User::factory()->owner()->create()] as $user) {
            $this->actingAs($user)
                ->delete(route('profile.destroy'), ['password' => 'password'])
                ->assertForbidden();

            $this->assertNotNull($user->fresh());
            $this->assertAuthenticatedAs($user, 'web');
        }
    }

    public function test_staff_cannot_delete_their_account_even_with_a_wrong_password()
    {
        // A recusa vem antes da validacao: nem serve de oraculo da password.
        $user = User::factory()->admin()->create();

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'wrong-password'])
            ->assertForbidden();

        $this->assertNotNull($user->fresh());
    }

    public function test_the_profile_page_hides_the_delete_button_from_staff()
    {
        $this->actingAs(User::factory()->admin()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('profile.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canDeleteAccount', false)
                ->where('canChangeEmail', false));

        $this->actingAs(User::factory()->owner()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('profile.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canDeleteAccount', false)
                ->where('canChangeEmail', true));
    }
}
