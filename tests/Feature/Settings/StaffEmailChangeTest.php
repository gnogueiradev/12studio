<?php

namespace Tests\Feature\Settings;

use App\Alerts\AlertChannel;
use App\Mail\StaffEmailChangedMail;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\StaffService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\ClientRepository;
use Tests\Feature\Alerts\FakesDiscord;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-12-10: o email de uma conta da equipa (o
 * destino do link de reposicao de password) mudava sem rasto. Agora so o
 * dono muda emails na equipa, e cada mudanca revoga as chaves, alerta o
 * #seguranca e avisa o email ANTIGO.
 */
class StaffEmailChangeTest extends TestCase
{
    use FakesDiscord;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->fakeDiscord();

        app(ClientRepository::class)->createPersonalAccessGrantClient('Chaves de API do 12studio', 'users');
    }

    public function test_an_admin_cannot_change_their_own_email(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'rita@12studio.test']);

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('profile.update'), ['name' => 'Rita', 'email' => 'atacante@example.com'])
            ->assertSessionHasErrors('email');

        $this->assertSame('rita@12studio.test', $admin->fresh()?->email);
        Mail::assertNothingQueued();
    }

    public function test_production_staff_cannot_change_their_own_email_but_can_change_the_name(): void
    {
        $staff = User::factory()->production()->create(['email' => 'joao@12studio.test']);

        $this->actingAs($staff)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('profile.update'), ['name' => 'Joao', 'email' => 'outro@example.com'])
            ->assertSessionHasErrors('email');

        $this->actingAs($staff)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('profile.update'), ['name' => 'Joao Silva', 'email' => 'joao@12studio.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Joao Silva', $staff->fresh()?->name);
    }

    public function test_the_owner_changing_their_email_revokes_keys_alerts_and_warns_the_old_address(): void
    {
        $owner = User::factory()->owner()->create(['name' => 'Dono', 'email' => 'dono@12studio.test']);
        app(ApiKeyService::class)->create($owner, 'Portátil', 'read', 30);

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('profile.update'), ['name' => 'Dono', 'email' => 'novo@12studio.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame('novo@12studio.test', $owner->fresh()?->email);
        $this->assertSame(0, $owner->tokens()->where('revoked', false)->count());

        $text = $this->embedText($this->alertEmbed(AlertChannel::SECURITY, 'Email da equipa mudado — Dono'));
        $this->assertStringContainsString('dono@12studio.test', $text);
        $this->assertStringContainsString('novo@12studio.test', $text);
        $this->assertStringContainsString('Chaves de API revogadas: 1', $text);

        Mail::assertQueued(StaffEmailChangedMail::class, fn (StaffEmailChangedMail $mail): bool => $mail->hasTo('dono@12studio.test')
            && ! $mail->hasTo('novo@12studio.test')
            && $mail->newEmail === 'novo@12studio.test');
    }

    public function test_the_owner_changing_a_staff_email_warns_the_old_address(): void
    {
        $owner = User::factory()->owner()->create(['name' => 'Dono']);
        $staff = User::factory()->admin()->create(['name' => 'Rita', 'email' => 'rita@12studio.test']);

        $this->actingAs($owner);
        app(StaffService::class)->update($staff, ['name' => 'Rita', 'email' => 'rita.nova@12studio.test', 'role' => User::ROLE_ADMIN], $owner);

        $this->assertAlerted(AlertChannel::SECURITY, 'Email da equipa mudado — Rita');
        Mail::assertQueued(StaffEmailChangedMail::class, fn (StaffEmailChangedMail $mail): bool => $mail->hasTo('rita@12studio.test')
            && str_contains($mail->by, 'Dono'));

        $rendered = (new StaffEmailChangedMail('Rita', 'rita@12studio.test', 'rita.nova@12studio.test', 'Dono, em Utilizadores', false))->render();
        $this->assertStringContainsString('rita.nova@12studio.test', $rendered);
    }

    public function test_a_customer_email_change_is_not_a_security_event(): void
    {
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt']);

        $customer->update(['email' => 'ana.nova@exemplo.pt']);

        Mail::assertNotQueued(StaffEmailChangedMail::class);
        $this->assertNotAlerted(AlertChannel::SECURITY, 'Email da equipa mudado');
    }
}
