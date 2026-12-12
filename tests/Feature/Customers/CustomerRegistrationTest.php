<?php

namespace Tests\Feature\Customers;

use App\Customers\CustomerLoginLinks;
use App\Jobs\IssueWelcomePromoCode;
use App\Mail\CustomerAccountExistsMail;
use App\Mail\CustomerLoginLinkMail;
use App\Mail\CustomerRegistrationMail;
use App\Models\CustomerRegistration;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Criar conta na montra: a resposta e sempre a mesma, a conta so funciona
 * depois de confirmar o email, e a confirmacao pede a palavra-passe escolhida.
 * Ate la a palavra-passe fica no registo pendente e nunca vai para uma conta
 * que ja exista (o cliente-sombra de uma compra).
 */
class CustomerRegistrationTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const PASSWORD = 'a-minha-palavra-passe';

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
    private function register(string $email = 'ana@exemplo.pt', array $extra = [], string $prefix = ''): TestResponse
    {
        return $this->from($prefix.'/criar-conta')->post($prefix.'/criar-conta', [
            'name' => 'Ana Silva',
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            ...$extra,
        ]);
    }

    /** O token do ultimo email de confirmacao para este endereco. */
    private function sentToken(string $email = 'ana@exemplo.pt'): string
    {
        $mail = Mail::queued(CustomerRegistrationMail::class, fn (CustomerRegistrationMail $mail): bool => $mail->hasTo($email))->last();
        $this->assertInstanceOf(CustomerRegistrationMail::class, $mail);
        preg_match('#/criar-conta/([A-Za-z0-9]{64})$#', $mail->url, $found);

        return $found[1];
    }

    /** @return TestResponse<Response> */
    private function activate(string $token, string $password = self::PASSWORD, string $prefix = ''): TestResponse
    {
        return $this->from($prefix.'/criar-conta/'.$token)->post($prefix.'/criar-conta/'.$token.'/ativar', ['password' => $password]);
    }

    public function test_the_page_shows_the_form(): void
    {
        $this->get('/criar-conta?voltar=/finalizar')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/account/register')
                ->where('returnTo', '/finalizar')
                ->where('sent', false));
    }

    public function test_registering_sends_the_confirmation_and_creates_no_account(): void
    {
        $this->register(' Ana@Exemplo.pt ')->assertRedirect('/criar-conta');

        $this->get('/criar-conta')->assertInertia(fn (Assert $page) => $page->where('sent', true));
        $this->assertSame(0, User::query()->count());

        // So os hashes ficam: nem a palavra-passe nem o segredo do link.
        $row = CustomerRegistration::query()->sole();
        $this->assertSame('ana@exemplo.pt', $row->email);
        $this->assertSame('Ana Silva', $row->name);
        $this->assertNotSame(self::PASSWORD, $row->password);
        $this->assertTrue(Hash::check(self::PASSWORD, $row->password));
        $this->assertSame(hash('sha256', $this->sentToken()), $row->token_hash);
        $this->assertEqualsWithDelta(now()->addDay()->getTimestamp(), $row->expires_at->getTimestamp(), 2);

        $mail = Mail::queued(CustomerRegistrationMail::class)->sole();
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/').'/criar-conta/', $mail->url);
    }

    public function test_the_answer_is_the_same_for_any_email(): void
    {
        User::factory()->create(['email' => 'rui@exemplo.pt']);
        User::factory()->admin()->create(['email' => 'chefe@exemplo.pt']);

        $answers = [];

        foreach (['nova@exemplo.pt', 'RUI@exemplo.pt', 'chefe@exemplo.pt'] as $email) {
            $response = $this->register($email);
            $response->assertRedirect('/criar-conta');
            $answers[] = [$response->headers->get('Location'), session('customer_registration_sent')];
        }

        $this->assertSame([$answers[0], $answers[0], $answers[0]], $answers);

        // A conta ja confirmada recebe o "ja tens conta", e nada muda nela.
        Mail::assertQueued(CustomerRegistrationMail::class, 1);
        Mail::assertQueued(CustomerRegistrationMail::class, fn (CustomerRegistrationMail $mail): bool => $mail->hasTo('nova@exemplo.pt'));
        Mail::assertQueued(CustomerAccountExistsMail::class, 1);
        Mail::assertQueued(CustomerAccountExistsMail::class, fn (CustomerAccountExistsMail $mail): bool => $mail->hasTo('rui@exemplo.pt'));
        $this->assertSame(1, CustomerRegistration::query()->count());
        $this->assertFalse(Hash::check(self::PASSWORD, (string) User::query()->where('email', 'rui@exemplo.pt')->value('password')));
    }

    public function test_the_password_must_be_confirmed(): void
    {
        $this->register(extra: ['password_confirmation' => 'outra-coisa'])->assertSessionHasErrors('password');
        $this->register(extra: ['password' => 'curta', 'password_confirmation' => 'curta'])->assertSessionHasErrors('password');
        $this->register(extra: ['name' => ''])->assertSessionHasErrors('name');

        Mail::assertNothingQueued();
        $this->assertSame(0, CustomerRegistration::query()->count());
    }

    public function test_opening_the_link_does_not_activate(): void
    {
        $this->register();
        $token = $this->sentToken();

        $this->get('/criar-conta/'.$token)
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/account/activate')
                ->where('email', 'a***@exemplo.pt')
                ->where('token', $token));

        $this->assertNull(CustomerRegistration::query()->sole()->used_at);
        $this->assertSame(0, User::query()->count());
    }

    public function test_activating_creates_the_account_and_signs_in(): void
    {
        Queue::fake([IssueWelcomePromoCode::class]);
        $old = Order::factory()->create(['email' => 'Ana@Exemplo.pt', 'user_id' => null]);
        $this->register(extra: ['voltar' => '/finalizar']);

        $this->activate($this->sentToken())
            ->assertRedirect('/finalizar')
            ->assertSessionHas('inertia.flash_data.toast.message', trans('store.account.activated'));

        $ana = User::query()->where('email', 'ana@exemplo.pt')->sole();
        $this->assertAuthenticatedAs($ana, 'customer');
        $this->assertSame('Ana Silva', $ana->name);
        $this->assertFalse($ana->isStaff());
        $this->assertNotNull($ana->email_verified_at);
        $this->assertTrue(Hash::check(self::PASSWORD, (string) $ana->password));
        $this->assertSame($ana->id, $old->fresh()?->user_id);
        $this->assertNotNull(CustomerRegistration::query()->sole()->used_at);

        // A primeira prova do email e o registo: o codigo de boas-vindas.
        Queue::assertPushed(IssueWelcomePromoCode::class, fn (IssueWelcomePromoCode $job): bool => $job->email === 'ana@exemplo.pt');

        // E a partir dai entra-se com a palavra-passe.
        Auth::guard('customer')->logout();
        $this->from('/entrar')->post('/entrar', ['email' => 'ana@exemplo.pt', 'password' => self::PASSWORD])->assertRedirect('/conta');
    }

    public function test_the_wrong_password_does_not_activate_nor_spend_the_link(): void
    {
        $this->register();
        $token = $this->sentToken();

        $this->activate($token, 'nao-e-esta')
            ->assertRedirect('/criar-conta/'.$token)
            ->assertSessionHasErrors(['password' => trans('store.account.activate_password_wrong')]);

        $this->assertGuest('customer');
        $this->assertSame(0, User::query()->count());
        $this->assertNull(CustomerRegistration::query()->sole()->used_at);

        $this->activate($token)->assertRedirect('/conta');
    }

    public function test_guessing_the_password_is_rate_limited_per_link(): void
    {
        $this->register();
        $token = $this->sentToken();

        foreach (range(1, 5) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->activate($token, "palpite-{$i}")
                ->assertSessionHasErrors('password');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->activate($token)->assertTooManyRequests();
        $this->assertGuest('customer');
    }

    /**
     * Alguem regista o email de uma cliente que ja comprou (o cliente-sombra
     * de uma compra) com uma palavra-passe dele. O email de confirmacao vai
     * para ela; carregar nele nao basta para ativar, e a conta dela nunca fica
     * com a palavra-passe dele.
     */
    public function test_someone_registering_another_persons_email_never_gets_into_her_account(): void
    {
        $ana = User::factory()->unverified()->create(['email' => 'ana@exemplo.pt', 'name' => 'ana']);
        $before = (string) $ana->password;
        $order = Order::factory()->paid()->create(['email' => 'ana@exemplo.pt', 'user_id' => $ana->id]);

        $this->register(extra: ['name' => 'Atacante', 'password' => 'do-atacante', 'password_confirmation' => 'do-atacante']);
        $token = $this->sentToken();

        // A conta nao mudou, e o atacante nao entra com a palavra-passe dele.
        $this->assertSame($before, (string) $ana->fresh()?->password);
        $this->from('/entrar')->post('/entrar', ['email' => 'ana@exemplo.pt', 'password' => 'do-atacante'])
            ->assertSessionHasErrors(['email' => trans('store.account.not_confirmed')]);
        $this->assertGuest('customer');

        // A dona do email abre o link, mas nao sabe a palavra-passe dele.
        $this->get('/criar-conta/'.$token)->assertOk();
        $this->activate($token, 'a-que-ela-tentar')->assertSessionHasErrors('password');

        $this->assertSame($before, (string) $ana->fresh()?->password);
        $this->assertNull($ana->fresh()?->email_verified_at);
        $this->assertSame($ana->id, $order->fresh()?->user_id);
        $this->assertGuest('customer');
    }

    public function test_activating_gives_the_password_to_the_customer_of_a_purchase(): void
    {
        // Comprou sem conta (o nome e a parte do email antes do @) e agora
        // cria a conta com o mesmo email: e a mesma conta, com as compras.
        $ana = User::factory()->unverified()->create(['email' => 'ana@exemplo.pt', 'name' => 'ana']);
        $order = Order::factory()->paid()->create(['email' => 'ana@exemplo.pt', 'user_id' => $ana->id]);

        $this->register();
        $this->activate($this->sentToken())->assertRedirect('/conta');

        $fresh = $ana->fresh();
        $this->assertAuthenticatedAs($ana, 'customer');
        $this->assertSame('Ana Silva', $fresh?->name);
        $this->assertNotNull($fresh?->email_verified_at);
        $this->assertTrue(Hash::check(self::PASSWORD, (string) $fresh?->password));
        $this->assertSame($ana->id, $order->fresh()?->user_id);
        $this->assertSame(1, User::query()->count());
    }

    public function test_an_old_registration_link_never_undoes_a_password_chosen_later(): void
    {
        // Comprou sem conta, registou-se e nao confirmou; depois recuperou a
        // conta pelo "Esqueci-me" com outra palavra-passe.
        $ana = User::factory()->unverified()->create(['email' => 'ana@exemplo.pt', 'name' => 'ana']);
        $this->register();
        $token = $this->sentToken();

        app(CustomerLoginLinks::class)->send('ana@exemplo.pt');
        $link = Str::afterLast(Mail::queued(CustomerLoginLinkMail::class)->sole()->url, '/');
        $this->assertNotNull(app(CustomerLoginLinks::class)->enter($link, 'a-que-escolhi-depois'));

        $this->activate($token)->assertRedirect('/entrar');
        $this->assertTrue(Hash::check('a-que-escolhi-depois', (string) $ana->fresh()?->password));
        $this->assertNotNull(CustomerRegistration::query()->sole()->used_at);
    }

    public function test_the_link_works_once_and_expires(): void
    {
        $this->register();
        $token = $this->sentToken();

        $this->activate($token)->assertRedirect('/conta');
        Auth::guard('customer')->logout();

        $this->activate($token)
            ->assertRedirect('/entrar')
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->get('/criar-conta/'.$token)->assertInertia(fn (Assert $page) => $page->where('email', null));

        $this->register('rui@exemplo.pt');
        $late = $this->sentToken('rui@exemplo.pt');
        $this->travel(25)->hours();

        $this->activate($late)->assertRedirect('/entrar');
        $this->assertSame(1, User::query()->count());
    }

    public function test_registering_again_kills_the_previous_link(): void
    {
        $this->register();
        $first = $this->sentToken();
        $this->register(extra: ['password' => 'a-segunda-escolha', 'password_confirmation' => 'a-segunda-escolha']);
        $second = $this->sentToken();

        $this->assertNotSame($first, $second);
        $this->activate($first)->assertRedirect('/entrar');
        $this->activate($second, 'a-segunda-escolha')->assertRedirect('/conta');
    }

    public function test_staff_or_a_disabled_account_never_activates(): void
    {
        $this->register('chefe@exemplo.pt');
        $token = $this->sentToken('chefe@exemplo.pt');

        // A conta passou a ser da equipa entre o registo e a confirmacao.
        $admin = User::factory()->admin()->create(['email' => 'chefe@exemplo.pt']);

        $this->activate($token)->assertRedirect('/entrar');
        $this->assertGuest('customer');
        $this->assertFalse(Hash::check(self::PASSWORD, (string) $admin->fresh()?->password));
    }

    public function test_the_newsletter_box_subscribes_only_once_the_email_is_confirmed(): void
    {
        $this->register(extra: ['newsletter' => true]);

        $this->assertSame(0, NewsletterSubscription::query()->count());

        $this->activate($this->sentToken())->assertRedirect('/conta');

        $subscription = NewsletterSubscription::query()->sole();
        $this->assertSame('ana@exemplo.pt', $subscription->email);
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);
        $this->assertSame(NewsletterSubscription::SOURCE_REGISTRATION, $subscription->source);
    }

    public function test_without_the_box_nothing_is_subscribed(): void
    {
        $this->register();
        $this->activate($this->sentToken())->assertRedirect('/conta');

        $this->assertSame(0, NewsletterSubscription::query()->count());
    }

    public function test_resending_sends_a_new_link_and_kills_the_old_one(): void
    {
        $this->register();
        $old = $this->sentToken();

        $this->from('/entrar')->post('/criar-conta/reenviar', ['email' => 'ANA@exemplo.pt'])
            ->assertRedirect('/entrar')
            ->assertSessionHas('inertia.flash_data.toast.message', trans('store.account.resent'));
        $new = $this->sentToken();

        $this->assertNotSame($old, $new);
        $this->activate($old)->assertRedirect('/entrar');
        $this->activate($new)->assertRedirect('/conta');
    }

    public function test_resending_for_an_email_without_a_registration_sends_nothing(): void
    {
        User::factory()->create(['email' => 'rui@exemplo.pt']);

        $this->from('/entrar')->post('/criar-conta/reenviar', ['email' => 'rui@exemplo.pt'])->assertRedirect('/entrar');
        $this->from('/entrar')->post('/criar-conta/reenviar', ['email' => 'ninguem@exemplo.pt'])->assertRedirect('/entrar');

        Mail::assertNothingQueued();
    }

    public function test_registering_is_rate_limited_with_the_other_account_emails(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->register()->assertRedirect('/criar-conta');
        }

        // O mesmo limite do "Esqueci-me": cada pedido manda um email.
        $this->register()->assertTooManyRequests();
        $this->from('/entrar')->post('/criar-conta/reenviar', ['email' => 'ana@exemplo.pt'])->assertTooManyRequests();
    }

    public function test_the_language_prefix_keeps_the_link_in_that_language(): void
    {
        $this->register(prefix: '/en')->assertRedirect('/en/criar-conta');

        $mail = Mail::queued(CustomerRegistrationMail::class)->sole();
        $this->assertMatchesRegularExpression('#/en/criar-conta/[A-Za-z0-9]{64}$#', $mail->url);

        $this->activate($this->sentToken(), prefix: '/en')->assertRedirect('/en/conta');
        $this->assertSame('en', User::query()->sole()->locale);
    }
}
