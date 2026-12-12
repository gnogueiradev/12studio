<?php

namespace Tests\Feature\Customers;

use App\Models\CustomerLoginToken;
use App\Models\CustomerRegistration;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Entrar na conta de cliente com email e palavra-passe (POST /entrar), e mudar
 * a palavra-passe na conta. O erro e sempre o mesmo, haja conta ou nao; so
 * clientes com o email confirmado entram, e a equipa nunca entra por aqui.
 */
class CustomerPasswordLoginTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const PASSWORD = 'palavra-passe-certa';

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return TestResponse<Response>
     */
    private function login(string $email, string $password = self::PASSWORD, array $extra = [], string $prefix = ''): TestResponse
    {
        return $this->from($prefix.'/entrar')->post($prefix.'/entrar', [
            'email' => $email,
            'password' => $password,
            ...$extra,
        ]);
    }

    private function customer(string $email = 'ana@exemplo.pt'): User
    {
        return User::factory()->create(['email' => $email, 'password' => self::PASSWORD]);
    }

    public function test_the_login_page_shows_the_password_form(): void
    {
        $this->get('/entrar')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/account/login')
                ->missing('unconfirmed'));
    }

    public function test_a_confirmed_customer_signs_in_with_the_password(): void
    {
        $customer = $this->customer();

        $response = $this->login(' ANA@exemplo.pt ', extra: ['remember' => true]);

        $response->assertRedirect('/conta');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertCookie(Auth::guard('customer')->getRecallerName());
        $this->assertAuthenticatedAs($customer, 'customer');
        $this->assertGuest('web');
    }

    public function test_without_keep_me_signed_in_there_is_no_remember_cookie(): void
    {
        $this->customer();

        $this->login('ana@exemplo.pt', extra: ['remember' => false])
            ->assertRedirect('/conta')
            ->assertCookieMissing(Auth::guard('customer')->getRecallerName());
    }

    public function test_the_error_is_the_same_whoever_the_email_is(): void
    {
        $this->customer();
        // A palavra-passe certa nao chega para a equipa, para uma conta
        // desativada, nem para um cliente-sombra que nunca provou o email.
        User::factory()->admin()->create(['email' => 'chefe@exemplo.pt', 'password' => self::PASSWORD]);
        User::factory()->disabled()->create(['email' => 'saiu@exemplo.pt', 'password' => self::PASSWORD]);
        User::factory()->unverified()->create(['email' => 'sombra@exemplo.pt', 'password' => self::PASSWORD]);

        $answers = [];

        foreach ([
            ['ana@exemplo.pt', 'errada-de-todo'],
            ['ninguem@exemplo.pt', self::PASSWORD],
            ['chefe@exemplo.pt', self::PASSWORD],
            ['saiu@exemplo.pt', self::PASSWORD],
            ['sombra@exemplo.pt', self::PASSWORD],
        ] as [$email, $password]) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.count($answers)])->login($email, $password);

            $response->assertRedirect('/entrar');
            $response->assertSessionHasErrors(['email' => trans('store.account.login_failed')]);
            $response->assertSessionMissing('customer_unconfirmed');
            $answers[] = $response->headers->get('Location');
            $this->assertGuest('customer');
        }

        $this->assertCount(1, array_unique($answers));
    }

    public function test_the_return_path_is_kept_and_checked(): void
    {
        $this->customer();

        $this->login('ana@exemplo.pt', extra: ['voltar' => '/finalizar'])->assertRedirect('/finalizar');
        Auth::guard('customer')->logout();

        $this->login('ana@exemplo.pt', extra: ['voltar' => '//evil.com'])->assertRedirect('/conta');
        Auth::guard('customer')->logout();

        // Um erro volta ao /entrar com o caminho de volta, ja validado.
        $this->login('ana@exemplo.pt', 'errada-de-todo', ['voltar' => '/finalizar'])
            ->assertRedirect('/entrar?voltar='.rawurlencode('/finalizar'));
    }

    public function test_the_language_prefix_is_kept(): void
    {
        $this->customer();

        $this->login('ana@exemplo.pt', prefix: '/en')->assertRedirect('/en/conta');
        Auth::guard('customer')->logout();
        $this->login('ana@exemplo.pt', 'errada-de-todo', prefix: '/en')->assertRedirect('/en/entrar');
    }

    public function test_attempts_are_limited_per_email_and_address(): void
    {
        $this->customer();

        foreach (range(1, 5) as $ignored) {
            $this->login('ana@exemplo.pt', 'errada-de-todo')->assertSessionHasErrors('email');
        }

        // Nem com a certa: o limite corre antes de se ver a palavra-passe.
        $this->login('Ana@Exemplo.pt')->assertTooManyRequests();
        $this->assertGuest('customer');

        // Outro IP ainda entra: quem gasta as tentativas nao tranca a dona.
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->login('ana@exemplo.pt')->assertRedirect('/conta');
    }

    public function test_many_addresses_cannot_try_one_account_without_end(): void
    {
        $this->customer();

        foreach (range(1, 20) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->login('ana@exemplo.pt', 'errada-de-todo')
                ->assertSessionHasErrors('email');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->login('ana@exemplo.pt')
            ->assertTooManyRequests();
    }

    /**
     * Uma mensagem propria para o registo por confirmar dizia que emails ja
     * tinham conta: regista-se o email de outra pessoa com uma palavra-passe
     * e tenta-se entrar com ela. Agora a resposta e a mesma de qualquer erro.
     */
    public function test_the_password_of_an_unconfirmed_registration_gets_the_same_error(): void
    {
        CustomerRegistration::query()->create([
            'email' => 'ana@exemplo.pt',
            'name' => 'Ana',
            'password' => Hash::make(self::PASSWORD),
            'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDay(),
        ]);

        $wrong = $this->login('ana@exemplo.pt', 'errada-de-todo')
            ->assertSessionHasErrors(['email' => trans('store.account.login_failed')]);

        $right = $this->login('ana@exemplo.pt')
            ->assertRedirect('/entrar')
            ->assertSessionHasErrors(['email' => trans('store.account.login_failed')]);
        $this->assertSame($wrong->headers->get('Location'), $right->headers->get('Location'));
        $this->assertGuest('customer');

        // A pagina seguinte nao sabe de registo nenhum.
        $this->get('/entrar')->assertInertia(fn (Assert $page) => $page->missing('unconfirmed'));
        $this->assertSame(0, User::query()->count());
    }

    /**
     * Com sessao iniciada na propria conta, o POST /entrar a tentar o email de
     * outra pessoa cai no mesmo teto por email que um visitante: a conta de
     * quem tenta nao troca o limite por vitima pelo limite dela.
     */
    public function test_a_signed_in_customer_cannot_try_another_account_without_end(): void
    {
        $this->customer();
        $attacker = $this->customer('rui@exemplo.pt');
        $this->actingAs($attacker, 'customer');

        foreach (range(1, 20) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->login('ana@exemplo.pt', 'errada-'.$i)
                ->assertSessionHasErrors('email');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->login('ana@exemplo.pt')
            ->assertTooManyRequests();
    }

    public function test_the_fields_are_required(): void
    {
        $this->from('/entrar')->post('/entrar', ['email' => ['ana@exemplo.pt'], 'password' => ''])
            ->assertSessionHasErrors(['email', 'password']);
        $this->assertGuest('customer');
    }

    public function test_the_customer_changes_the_password_in_the_account(): void
    {
        $customer = $this->customer();
        $customer->forceFill(['remember_token' => 'antigo'])->save();
        Auth::guard('customer')->login($customer);

        $this->from('/conta')->patch('/conta/palavra-passe', [
            'current_password' => 'errada-de-todo',
            'password' => 'outra-palavra-passe',
            'password_confirmation' => 'outra-palavra-passe',
        ])->assertRedirect('/conta')->assertSessionHasErrors(['current_password' => trans('store.account.password_current_wrong')]);
        $this->assertTrue(Hash::check(self::PASSWORD, (string) $customer->fresh()?->password));

        $this->from('/conta')->patch('/conta/palavra-passe', [
            'current_password' => self::PASSWORD,
            'password' => 'outra-palavra-passe',
            'password_confirmation' => 'nao-e-igual',
        ])->assertSessionHasErrors('password');

        $this->from('/conta')->patch('/conta/palavra-passe', [
            'current_password' => self::PASSWORD,
            'password' => 'outra-palavra-passe',
            'password_confirmation' => 'outra-palavra-passe',
        ])->assertRedirect('/conta')
            ->assertSessionHas('inertia.flash_data.toast.message', trans('store.account.password_saved'));

        $fresh = $customer->fresh();
        $this->assertTrue(Hash::check('outra-palavra-passe', (string) $fresh?->password));
        // O "manter a sessao" dos outros aparelhos deixa de servir; este
        // browser continua dentro.
        $this->assertNotSame('antigo', $fresh?->getRememberToken());
        $this->assertAuthenticatedAs($customer, 'customer');
    }

    public function test_a_password_changed_elsewhere_ends_the_session_on_any_store_page(): void
    {
        $customer = $this->customer();

        // Entrou e ficou pelo carrinho, sem passar pela conta.
        $this->login('ana@exemplo.pt', extra: ['voltar' => '/carrinho'])->assertRedirect('/carrinho');
        // Cada pedido le o cliente da base de dados, como no servidor (o
        // teste guardava o da memoria, com a palavra-passe antiga).
        Auth::forgetGuards();
        $this->get('/carrinho')->assertOk();
        $this->assertAuthenticatedAs($customer, 'customer');

        // A dona da conta recupera-a noutro sitio.
        $customer->forceFill(['password' => 'a-nova-dela'])->save();

        Auth::forgetGuards();
        $this->get('/carrinho')->assertOk();
        $this->assertGuest('customer');
    }

    public function test_changing_the_password_keeps_this_session_and_ends_the_pending_links(): void
    {
        $customer = $this->customer();
        $this->login('ana@exemplo.pt')->assertRedirect('/conta');
        $sessionBefore = session()->getId();

        CustomerLoginToken::query()->create([
            'email' => 'ana@exemplo.pt',
            'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addMinutes(20),
        ]);

        $this->from('/conta')->patch('/conta/palavra-passe', [
            'current_password' => self::PASSWORD,
            'password' => 'outra-palavra-passe',
            'password_confirmation' => 'outra-palavra-passe',
        ])->assertRedirect('/conta')
            // Nao tinha "manter a sessao" neste browser: continua sem ele.
            ->assertCookieMissing(Auth::guard('customer')->getRecallerName());
        // Id de sessao novo: um apanhado antes da mudanca deixa de servir.
        $this->assertNotSame($sessionBefore, session()->getId());

        Auth::forgetGuards();
        $this->get('/conta')->assertOk();
        $this->assertAuthenticatedAs($customer, 'customer');
        $this->assertNotNull(CustomerLoginToken::query()->sole()->used_at);
    }

    public function test_changing_the_password_is_limited_per_account(): void
    {
        $customer = $this->customer();
        Auth::guard('customer')->login($customer);

        foreach (range(1, 10) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i])
                ->from('/conta')->patch('/conta/palavra-passe', ['current_password' => 'errada-'.$i, 'password' => 'x', 'password_confirmation' => 'x'])
                ->assertRedirect();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->from('/conta')->patch('/conta/palavra-passe', ['current_password' => self::PASSWORD, 'password' => 'x', 'password_confirmation' => 'x'])
            ->assertStatus(429);
    }

    public function test_changing_the_password_needs_a_customer_session(): void
    {
        $this->patch('/conta/palavra-passe', [
            'current_password' => self::PASSWORD,
            'password' => 'outra-palavra-passe',
            'password_confirmation' => 'outra-palavra-passe',
        ])->assertRedirect();

        $this->assertGuest('customer');
    }
}
