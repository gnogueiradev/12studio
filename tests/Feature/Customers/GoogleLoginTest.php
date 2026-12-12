<?php

namespace Tests\Feature\Customers;

use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Auth\Events\Registered;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as GoogleUser;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Entrar com o Google: so com o email verificado pelo Google, primeiro pelo
 * identificador do Google e depois pelo email. A equipa, as contas desativadas,
 * os emails ambiguos e um Google diferente do que a conta ja tem nunca entram,
 * e todos ouvem a mesma mensagem. Um cancelamento ou erro do Google volta a
 * /entrar sem chegar ao Discord.
 */
class GoogleLoginTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'access.store_open' => true,
            'app.url' => 'https://12studio.test',
            'services.google.client_id' => 'id-de-teste.apps.googleusercontent.com',
            'services.google.client_secret' => 'segredo-de-teste',
        ]);
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
    }

    /** O que o Google devolve (o `sub`, o email e se o verificou). */
    private function google(string $id, string $email, mixed $verified = true, ?string $name = 'Ana Silva'): void
    {
        Socialite::fake('google', (new GoogleUser)
            ->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified, 'name' => $name])
            ->map(['id' => $id, 'email' => $email, 'name' => $name]));
    }

    /**
     * O regresso do Google, com o que o POST deixou na sessao.
     *
     * @param  array<string, mixed>  $pending
     * @return TestResponse<Response>
     */
    private function returnFromGoogle(array $pending = [], string $query = ''): TestResponse
    {
        return $this->withSession(['google_login' => [
            'newsletter' => false,
            'locale' => 'pt',
            'return_to' => null,
            ...$pending,
        ]])->get('/entrar/google/retorno'.$query);
    }

    private function refusal(string $locale = 'pt'): string
    {
        return trans('store.account.google_failed', [], $locale);
    }

    public function test_the_button_is_hidden_without_keys(): void
    {
        $this->get('/entrar')->assertInertia(fn (Assert $page) => $page
            ->component('store/account/login')
            ->where('googleEnabled', true));

        config(['services.google.client_secret' => '']);
        $this->get('/entrar')->assertInertia(fn (Assert $page) => $page->where('googleEnabled', false));

        config(['services.google.client_id' => null, 'services.google.client_secret' => 'segredo-de-teste']);
        $this->get('/entrar')->assertInertia(fn (Assert $page) => $page->where('googleEnabled', false));

        // Sem chaves, o POST tambem nao leva a lado nenhum.
        $this->post('/entrar/google')->assertNotFound();
    }

    public function test_the_button_posts_and_goes_to_google(): void
    {
        $response = $this->post('/en/entrar/google', ['newsletter' => true, 'voltar' => '/en/finalizar']);

        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/', $location);
        // O retorno monta-se a partir do APP_URL, sem idioma, nunca do pedido.
        $this->assertStringContainsString('redirect_uri='.urlencode('https://12studio.test/entrar/google/retorno'), $location);
        $response->assertHeader('Referrer-Policy', 'no-referrer');

        $response->assertSessionHas('google_login.newsletter', true);
        $response->assertSessionHas('google_login.locale', 'en');
        $response->assertSessionHas('google_login.return_to', '/en/finalizar');

        // Pelo formulario do Inertia: um 409 que manda o browser la de vez.
        $inertia = $this->withHeaders(['X-Inertia' => 'true'])->post('/entrar/google');
        $inertia->assertStatus(409);
        $this->assertStringStartsWith('https://accounts.google.com/', (string) $inertia->headers->get('X-Inertia-Location'));
        $this->flushHeaders();

        // Sem caixa e com um caminho de volta forjado.
        $this->post('/entrar/google', ['voltar' => '//evil.com'])->assertRedirect();
        $this->assertSame(['newsletter' => false, 'locale' => 'pt', 'return_to' => null], session('google_login'));
    }

    public function test_the_button_is_rate_limited(): void
    {
        foreach (range(1, 10) as $ignored) {
            $this->post('/entrar/google')->assertRedirect();
        }

        $this->post('/entrar/google')->assertTooManyRequests();
    }

    public function test_a_new_email_creates_a_customer_and_signs_in(): void
    {
        Event::fake([Registered::class]);
        $old = Order::factory()->create(['email' => 'ANA@exemplo.pt', 'user_id' => null]);
        $this->google('g-1', 'ana@exemplo.pt');

        $response = $this->returnFromGoogle();

        $response->assertRedirect('/conta');
        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertSessionMissing('google_login');

        $user = User::query()->where('email', 'ana@exemplo.pt')->sole();
        $this->assertAuthenticatedAs($user, 'customer');
        $this->assertSame('g-1', $user->google_id);
        $this->assertSame('Ana Silva', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame($user->id, $old->fresh()?->user_id);
        Event::assertDispatched(Registered::class, fn (Registered $event): bool => $event->user->is($user));

        // Sem nome no Google, o que esta antes da arroba.
        $this->app['auth']->guard('customer')->logout();
        $this->google('g-2', 'rui@exemplo.pt', name: null);
        $this->returnFromGoogle()->assertRedirect('/conta');
        $this->assertSame('rui', User::query()->where('email', 'rui@exemplo.pt')->value('name'));
    }

    public function test_an_existing_customer_is_linked_by_email(): void
    {
        Event::fake([Registered::class]);
        // Uma conta-sombra, criada numa compra: a primeira prova do email.
        $ana = User::factory()->unverified()->create(['email' => 'Ana@Exemplo.pt', 'name' => 'Ana']);
        $old = Order::factory()->create(['email' => 'ana@exemplo.pt', 'user_id' => null]);
        $this->google('g-1', 'ana@exemplo.pt', name: 'Outro Nome');

        $this->returnFromGoogle()->assertRedirect('/conta');

        $this->assertAuthenticatedAs($ana, 'customer');
        $ana->refresh();
        $this->assertSame('g-1', $ana->google_id);
        $this->assertSame('Ana@Exemplo.pt', $ana->email);
        $this->assertSame('Ana', $ana->name);
        $this->assertNotNull($ana->email_verified_at);
        $this->assertSame($ana->id, $old->fresh()?->user_id);
        $this->assertSame(1, User::query()->count());
        Event::assertDispatched(Registered::class, 1);

        // Uma conta ja provada nao e registo outra vez.
        $this->app['auth']->guard('customer')->logout();
        $this->returnFromGoogle()->assertRedirect('/conta');
        Event::assertDispatched(Registered::class, 1);
    }

    public function test_the_google_id_wins_over_a_changed_email(): void
    {
        $ana = User::factory()->create(['email' => 'ana@exemplo.pt']);
        $ana->forceFill(['google_id' => 'g-1'])->save();
        $this->google('g-1', 'ana.nova@gmail.com');

        $this->returnFromGoogle()->assertRedirect('/conta');

        $this->assertAuthenticatedAs($ana, 'customer');
        $this->assertSame('ana@exemplo.pt', $ana->fresh()?->email);
        $this->assertSame(1, User::query()->count());
    }

    public function test_an_unverified_google_email_is_refused(): void
    {
        foreach ([false, null, 'false', 1, '1'] as $verified) {
            $this->google('g-1', 'ana@exemplo.pt', $verified);

            $this->returnFromGoogle()
                ->assertRedirect('/entrar')
                ->assertSessionMissing('google_login');

            $this->assertGuest('customer');
            $this->assertSame($this->refusal(), session('inertia.flash_data.toast')['message']);
            $this->assertSame('error', session('inertia.flash_data.toast')['type']);
        }

        $this->assertSame(0, User::query()->count());
    }

    public function test_staff_disabled_and_ambiguous_are_refused_with_the_same_message(): void
    {
        User::factory()->admin()->create(['email' => 'chefe@exemplo.pt']);
        User::factory()->production()->create(['email' => 'oficina@exemplo.pt']);
        User::factory()->disabled()->create(['email' => 'saiu@exemplo.pt']);
        User::factory()->create(['email' => 'Duplo@exemplo.pt']);
        User::factory()->create(['email' => 'duplo@exemplo.pt']);
        // Um cliente ja ligado ao Google que passou a equipa.
        $promoted = User::factory()->admin()->create(['email' => 'promovido@exemplo.pt']);
        $promoted->forceFill(['google_id' => 'g-promovido'])->save();

        $cases = [
            ['g-chefe', 'chefe@exemplo.pt'],
            ['g-oficina', 'oficina@exemplo.pt'],
            ['g-saiu', 'saiu@exemplo.pt'],
            ['g-duplo', 'duplo@exemplo.pt'],
            ['g-promovido', 'outro@exemplo.pt'],
        ];

        foreach ($cases as [$id, $email]) {
            $this->google($id, $email);

            $this->returnFromGoogle(['locale' => 'en'])->assertRedirect('/en/entrar');

            $this->assertGuest('customer');
            $this->assertSame($this->refusal('en'), session('inertia.flash_data.toast')['message']);
        }

        $this->assertSame(0, User::query()->whereNotNull('google_id')->where('google_id', '!=', 'g-promovido')->count());
        $this->assertSame(6, User::query()->count());
    }

    public function test_another_google_id_on_the_same_email_is_refused(): void
    {
        $ana = User::factory()->create(['email' => 'ana@exemplo.pt', 'name' => 'Ana']);
        $ana->forceFill(['google_id' => 'g-1'])->save();
        $before = $ana->fresh()?->getAttributes();
        $this->google('g-2', 'ana@exemplo.pt', name: 'Outra Pessoa');

        $this->returnFromGoogle()->assertRedirect('/entrar');

        $this->assertGuest('customer');
        $this->assertSame($this->refusal(), session('inertia.flash_data.toast')['message']);
        $this->assertSame($before, $ana->fresh()?->getAttributes());
        $this->assertSame(1, User::query()->count());
    }

    public function test_the_box_subscribes_confirmed_with_source_google(): void
    {
        $this->google('g-1', 'ana@exemplo.pt');
        $this->returnFromGoogle(['newsletter' => true])->assertRedirect('/conta');

        $user = User::query()->where('email', 'ana@exemplo.pt')->sole();
        $subscription = NewsletterSubscription::query()->sole();
        $this->assertSame('ana@exemplo.pt', $subscription->email);
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);
        $this->assertSame(NewsletterSubscription::SOURCE_GOOGLE, $subscription->source);
        $this->assertSame($user->id, $subscription->user_id);
        $this->assertNotNull($subscription->confirmed_at);

        // Sem a caixa, nada.
        $this->app['auth']->guard('customer')->logout();
        $this->google('g-2', 'rui@exemplo.pt');
        $this->returnFromGoogle()->assertRedirect('/conta');
        $this->assertSame(1, NewsletterSubscription::query()->count());
    }

    public function test_it_returns_to_the_page_and_language_it_came_from(): void
    {
        $this->google('g-1', 'ana@exemplo.pt');

        $this->returnFromGoogle(['locale' => 'en', 'return_to' => '/en/finalizar'])->assertRedirect('/en/finalizar');

        // Sem caminho de volta, a conta no idioma de onde se veio.
        $this->app['auth']->guard('customer')->logout();
        $this->returnFromGoogle(['locale' => 'en'])->assertRedirect('/en/conta');

        // Um caminho que nao passa no SafeReturnPath nunca sai da loja.
        $this->app['auth']->guard('customer')->logout();
        $this->returnFromGoogle(['locale' => 'pt', 'return_to' => '//evil.com'])->assertRedirect('/conta');

        // Um idioma que a loja nao tem fica o de omissao.
        $this->app['auth']->guard('customer')->logout();
        $this->returnFromGoogle(['locale' => 'xx'])->assertRedirect('/conta');
    }

    public function test_a_cancelled_or_failed_google_answer_goes_back_to_entrar(): void
    {
        Exceptions::fake();

        // Cancelar no Google: volta com ?error=access_denied e sem state.
        $this->returnFromGoogle(['locale' => 'en'], '?error=access_denied')
            ->assertRedirect('/en/entrar')
            ->assertSessionMissing('google_login');
        $this->assertSame('Could not sign in with Google. Please try again or sign in with your email and password.', session('inertia.flash_data.toast')['message']);
        $this->assertSame('error', session('inertia.flash_data.toast')['type']);

        foreach ([new InvalidStateException, new RuntimeException('Google em baixo')] as $exception) {
            Socialite::fake('google', fn () => throw $exception);

            $this->returnFromGoogle()->assertRedirect('/entrar');
            $this->assertSame('Não foi possível entrar com o Google. Tenta outra vez ou entra com o email e a palavra-passe.', session('inertia.flash_data.toast')['message']);
        }

        // Sem sessao do POST (o retorno aberto a mao), tambem.
        $this->get('/entrar/google/retorno')->assertRedirect('/entrar');

        $this->assertGuest('customer');
        Exceptions::assertNothingReported();
    }

    public function test_the_callback_with_the_shop_off_is_404(): void
    {
        $this->google('g-1', 'ana@exemplo.pt');
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'off');

        $this->returnFromGoogle()->assertNotFound();
        $this->post('/entrar/google')->assertNotFound();
        $this->assertGuest('customer');
        $this->assertSame(0, User::query()->count());
    }
}
