<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-11-27: mudar a password nao acabava com as
 * outras sessoes. Quem tivesse roubado a sessao do dono continuava la dentro
 * depois de ele mudar a password.
 */
class StaffSessionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_password_changed_elsewhere_ends_this_session(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin')->assertOk();

        // A password muda noutro sitio: um reset, outro browser, o dono.
        $admin->forceFill(['password' => Hash::make('outra-password-forte')])->save();

        $this->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_changing_the_password_here_keeps_this_session(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin')->assertOk();

        $this->from(route('security.edit'))->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'nova-password',
            'password_confirmation' => 'nova-password',
        ])->assertSessionHasNoErrors();

        $this->get('/admin')->assertOk();
    }

    public function test_changing_the_email_asks_for_the_password_again(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patch(route('profile.update'), ['name' => $admin->name, 'email' => 'outro@example.com'])
            ->assertRedirect(route('password.confirm'));

        $this->assertNotSame('outro@example.com', $admin->fresh()?->email);
    }

    public function test_the_profile_page_asks_for_the_password_before_showing_the_form(): void
    {
        // Reverificacao de 2026-11-28: pedida so no guardar, a confirmacao
        // mandava para a pagina da password e, de volta, o que se tinha
        // escrito perdia-se sem aviso. Como na pagina de Seguranca, pede-se
        // ao abrir.
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('profile.edit'))->assertRedirect(route('password.confirm'));

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('profile.edit'))
            ->assertOk();
    }

    public function test_the_profile_email_is_saved_in_lowercase(): void
    {
        // O Fortify baixa o email no login e o SQLite compara com
        // maiusculas: "Ana@" no perfil trancava a pessoa fora. O dono, que
        // na equipa e o unico que muda o seu email no perfil.
        $admin = User::factory()->owner()->create();

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('profile.update'), ['name' => $admin->name, 'email' => '  Ana.Silva@Example.com '])
            ->assertSessionHasNoErrors();

        $this->assertSame('ana.silva@example.com', $admin->fresh()?->email);
    }
}
