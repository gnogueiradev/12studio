<?php

namespace Tests\Feature\Customers;

use App\Mail\CustomerPasswordSetupMail;
use App\Models\CustomerLoginToken;
use App\Models\CustomerRegistration;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Depois do deploy das palavras-passe: quem criou conta pelo link (o email
 * provado desde `--since`) recebe um link para escolher a palavra-passe. Sem
 * `--send` so conta. O link vale 7 dias e e o mesmo do "Esqueci-me".
 */
class PasswordSetupLinksCommandTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        $this->travelTo(now()->setDate(2026, 12, 12)->setTime(15, 0));
    }

    /** @return array{today: User, earlier: User} */
    private function accounts(): array
    {
        $today = User::factory()->create(['email' => 'hoje@exemplo.pt', 'email_verified_at' => now()->subHours(3)]);
        $earlier = User::factory()->create(['email' => 'antes@exemplo.pt', 'email_verified_at' => now()->subDays(3)]);

        // Nenhum destes recebe: sombra por provar, Google, equipa, desativada.
        User::factory()->unverified()->create(['email' => 'sombra@exemplo.pt', 'created_at' => now()->subHour()]);
        User::factory()->create(['email' => 'google@exemplo.pt', 'email_verified_at' => now()->subHour(), 'google_id' => 'g-1']);
        User::factory()->admin()->create(['email' => 'chefe@exemplo.pt', 'email_verified_at' => now()->subHour()]);
        User::factory()->disabled()->create(['email' => 'saiu@exemplo.pt', 'email_verified_at' => now()->subHour()]);

        return ['today' => $today, 'earlier' => $earlier];
    }

    public function test_without_send_it_only_counts(): void
    {
        $this->accounts();

        $this->artisan('customers:password-setup-links', ['--since' => '2026-12-12'])
            ->expectsOutputToContain('Simulacao: receberiam 1.')
            ->doesntExpectOutputToContain('@')
            ->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertSame(0, CustomerLoginToken::query()->count());
    }

    public function test_it_sends_a_seven_day_link_to_the_accounts_proved_since_the_date(): void
    {
        ['today' => $today] = $this->accounts();

        $this->artisan('customers:password-setup-links', ['--since' => '2026-12-12', '--send' => true])
            ->expectsOutputToContain('Enviados: 1.')
            ->assertSuccessful();

        Mail::assertQueued(CustomerPasswordSetupMail::class, 1);
        $mail = Mail::queued(CustomerPasswordSetupMail::class)->sole();
        $this->assertTrue($mail->hasTo('hoje@exemplo.pt'));
        $this->assertMatchesRegularExpression('#/entrar/[A-Za-z0-9]{64}$#', $mail->url);

        $row = CustomerLoginToken::query()->sole();
        $this->assertSame('hoje@exemplo.pt', $row->email);
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $row->expires_at->getTimestamp(), 2);

        // O link e o do "Esqueci-me": seis dias depois ainda escolhe a
        // palavra-passe e entra.
        $this->travel(6)->days();
        $token = Str::afterLast($mail->url, '/');
        // Chegou sem a pessoa o pedir neste browser: a pagina pede o email.
        $this->from('/entrar/'.$token)
            ->post('/entrar/'.$token.'/confirmar', ['email' => 'hoje@exemplo.pt', 'password' => 'a-minha-nova', 'password_confirmation' => 'a-minha-nova'])
            ->assertRedirect('/conta');
        $this->assertTrue(Hash::check('a-minha-nova', (string) $today->fresh()?->password));
    }

    public function test_running_it_twice_sends_once_and_skips_who_already_registered_with_a_password(): void
    {
        $this->accounts();
        // Registou-se ja com a palavra-passe (o registo novo): tem-na.
        User::factory()->create(['email' => 'nova@exemplo.pt', 'email_verified_at' => now()->subMinutes(5)]);
        CustomerRegistration::query()->create([
            'email' => 'nova@exemplo.pt',
            'name' => 'Nova',
            'password' => Hash::make('x'),
            'token_hash' => hash('sha256', 'qualquer'),
            'expires_at' => now()->addDay(),
            'used_at' => now()->subMinutes(5),
        ]);

        $this->artisan('customers:password-setup-links', ['--since' => '2026-12-12', '--send' => true])
            ->expectsOutputToContain('Enviados: 1.')
            ->assertSuccessful();
        $this->artisan('customers:password-setup-links', ['--since' => '2026-12-12', '--send' => true])
            ->expectsOutputToContain('Enviados: 0.')
            ->assertSuccessful();

        Mail::assertQueued(CustomerPasswordSetupMail::class, 1);
    }

    public function test_an_earlier_date_takes_the_older_accounts_too(): void
    {
        $this->accounts();

        $this->artisan('customers:password-setup-links', ['--since' => '2026-12-01', '--send' => true])
            ->expectsOutputToContain('Enviados: 2.')
            ->assertSuccessful();

        Mail::assertQueued(CustomerPasswordSetupMail::class, 2);
    }

    public function test_the_date_is_required_and_checked(): void
    {
        $this->artisan('customers:password-setup-links')->assertFailed();
        $this->artisan('customers:password-setup-links', ['--since' => 'ontem'])->assertFailed();

        Mail::assertNothingQueued();
    }
}
