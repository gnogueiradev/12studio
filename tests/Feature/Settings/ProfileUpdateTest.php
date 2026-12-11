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
     * Uma conta da equipa (o dono incluido) nao se apaga a si propria: sai
     * pelo dono, em Equipa -> desativar (revisao de seguranca de 2026-12-10).
     */
    public function test_staff_cannot_delete_their_own_account(): void
    {
        foreach ([User::factory()->owner()->create(), User::factory()->admin()->create()] as $user) {
            $this->actingAs($user)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->delete('/settings/profile', ['password' => 'password'])
                ->assertMethodNotAllowed();

            $this->assertNotNull($user->fresh());
        }
    }

    public function test_the_profile_page_says_who_can_change_the_email()
    {
        $this->actingAs(User::factory()->admin()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('profile.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->missing('canDeleteAccount')
                ->where('canChangeEmail', false));

        $this->actingAs(User::factory()->owner()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('profile.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->missing('canDeleteAccount')
                ->where('canChangeEmail', true));
    }
}
