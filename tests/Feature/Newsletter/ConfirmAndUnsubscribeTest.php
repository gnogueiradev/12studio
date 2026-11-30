<?php

namespace Tests\Feature\Newsletter;

use App\Mail\NewsletterConfirmationMail;
use App\Models\NewsletterSubscription;
use App\Newsletter\Subscriptions;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Confirmar a inscricao e sair, pelos links dos emails. Abrir um link (GET) so
 * mostra o botao, porque os leitores de email abrem os links sozinhos; quem
 * age e o POST. Sair e a recusa de um clique do RFC 8058: chega sem sessao nem
 * CSRF e guarda-a a assinatura.
 */
class ConfirmAndUnsubscribeTest extends TestCase
{
    use RefreshDatabase;

    /** Pede a inscricao e devolve o segredo do link do email. */
    private function requestToken(string $email = 'ana@exemplo.pt'): string
    {
        Mail::fake();
        app(Subscriptions::class)->request($email, NewsletterSubscription::SOURCE_LOGIN_LINK);

        $token = '';
        Mail::assertQueued(NewsletterConfirmationMail::class, function ($mail) use (&$token): bool {
            $token = basename($mail->confirmUrl);

            return true;
        });

        return $token;
    }

    private function unsubscribePath(NewsletterSubscription $subscription): string
    {
        $url = app(Subscriptions::class)->unsubscribeUrl($subscription);

        return (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }

    /** Nos testes o Laravel salta o CSRF; aqui volta a estar ligado, como em producao. */
    private function enforceCsrf(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_opening_the_confirmation_link_changes_nothing(): void
    {
        $token = $this->requestToken();

        $this->get("/newsletter/confirmar/{$token}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/newsletter/confirm')
                ->where('token', $token)
                ->where('state', 'ready'));

        $this->assertSame(NewsletterSubscription::STATUS_PENDING, NewsletterSubscription::query()->firstOrFail()->status);
    }

    public function test_the_button_confirms(): void
    {
        $token = $this->requestToken();

        $this->post("/newsletter/confirmar/{$token}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/newsletter/confirm')
                ->where('state', 'done'));

        $subscription = NewsletterSubscription::query()->firstOrFail();
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);
        $this->assertNotNull($subscription->confirmed_at);
        $this->assertNull($subscription->confirmation_token_hash);

        // Um segundo clique com o mesmo link ja nao serve.
        $this->post("/newsletter/confirmar/{$token}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('state', 'invalid'));
        $this->get("/newsletter/confirmar/{$token}")
            ->assertInertia(fn (Assert $page) => $page->where('state', 'invalid'));
    }

    public function test_a_link_older_than_7_days_is_invalid(): void
    {
        $token = $this->requestToken();

        $this->travel(7)->days();
        $this->travel(1)->minutes();

        $this->get("/newsletter/confirmar/{$token}")
            ->assertInertia(fn (Assert $page) => $page->where('state', 'invalid'));
        $this->post("/newsletter/confirmar/{$token}")
            ->assertInertia(fn (Assert $page) => $page->where('state', 'invalid'));

        $this->assertSame(NewsletterSubscription::STATUS_PENDING, NewsletterSubscription::query()->firstOrFail()->status);
    }

    public function test_an_unknown_token_is_invalid(): void
    {
        $this->get('/newsletter/confirmar/'.str_repeat('a', 64))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('state', 'invalid'));
    }

    public function test_an_old_confirmation_after_unsubscribing_does_not_resubscribe(): void
    {
        $token = $this->requestToken();
        $subscription = NewsletterSubscription::query()->firstOrFail();

        // O link ainda nao foi usado: a pessoa confirma por outra via, sai, e
        // so depois clica no link antigo do email.
        app(Subscriptions::class)->unsubscribe($subscription);

        $this->post("/newsletter/confirmar/{$token}")
            ->assertInertia(fn (Assert $page) => $page->where('state', 'invalid'));

        $subscription->refresh();
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $subscription->status);
        $this->assertNull($subscription->confirmation_token_hash);
    }

    public function test_unsubscribe_needs_the_signature(): void
    {
        $subscription = NewsletterSubscription::factory()->create();
        $other = NewsletterSubscription::factory()->create();
        $path = $this->unsubscribePath($subscription);

        $this->get("/newsletter/sair/{$subscription->id}")->assertForbidden();
        $this->post("/newsletter/sair/{$subscription->id}")->assertForbidden();

        // A assinatura de uma inscricao nao serve para outra.
        $this->post(str_replace("/newsletter/sair/{$subscription->id}", "/newsletter/sair/{$other->id}", $path))->assertForbidden();

        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->fresh()?->status);
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $other->fresh()?->status);
    }

    public function test_opening_the_unsubscribe_link_changes_nothing(): void
    {
        $subscription = NewsletterSubscription::factory()->create();

        $this->get($this->unsubscribePath($subscription))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/newsletter/unsubscribe')
                ->where('action', $this->unsubscribePath($subscription))
                ->where('done', false));

        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->fresh()?->status);
    }

    public function test_one_click_post_unsubscribes_without_csrf(): void
    {
        $this->enforceCsrf();
        $subscription = NewsletterSubscription::factory()->create(['confirmation_token_hash' => str_repeat('b', 64)]);

        // Prova de que o CSRF esta mesmo ligado neste teste.
        $this->post('/conta/sair')->assertStatus(419);

        $this->call('POST', $this->unsubscribePath($subscription), ['List-Unsubscribe' => 'One-Click'])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('done', true));

        $subscription->refresh();
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $subscription->status);
        $this->assertNotNull($subscription->unsubscribed_at);
        $this->assertNull($subscription->confirmation_token_hash);

        // Repetir nao muda a data da saida.
        $first = $subscription->unsubscribed_at;
        $this->travel(1)->hours();
        $this->call('POST', $this->unsubscribePath($subscription), ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $this->assertEquals($first, $subscription->fresh()?->unsubscribed_at);
    }

    public function test_these_pages_work_with_the_shop_off(): void
    {
        config(['access.store_open' => false]);
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'off');
        $token = $this->requestToken();
        $subscription = NewsletterSubscription::query()->firstOrFail();

        $this->get("/newsletter/confirmar/{$token}")->assertOk();
        $this->get($this->unsubscribePath($subscription))->assertOk();
        $this->post($this->unsubscribePath($subscription), ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $subscription->fresh()?->status);
    }

    public function test_they_are_not_indexed(): void
    {
        $token = $this->requestToken();
        $subscription = NewsletterSubscription::query()->firstOrFail();

        foreach ([
            $this->get("/newsletter/confirmar/{$token}"),
            $this->get($this->unsubscribePath($subscription)),
            $this->post($this->unsubscribePath($subscription)),
        ] as $response) {
            $response
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertHeader('Referrer-Policy', 'no-referrer');
        }
    }

    public function test_the_english_confirmation_page_exists(): void
    {
        $token = $this->requestToken();

        $this->get("/en/newsletter/confirmar/{$token}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('state', 'ready'));
    }
}
