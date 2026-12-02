<?php

namespace Tests\Feature\Newsletter;

use App\Mail\NewsletterConfirmationMail;
use App\Mail\NewsletterInviteMail;
use App\Models\NewsletterSubscription;
use App\Models\User;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * O centro de preferencias: um link assinado (sem sessao) onde a pessoa
 * escolhe os temas da newsletter ou sai de tudo.
 */
class NewsletterPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function path(NewsletterSubscription $subscription): string
    {
        $url = app(Subscriptions::class)->preferencesUrl($subscription);

        return (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }

    public function test_preferences_page_needs_a_valid_signature(): void
    {
        $ana = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $rui = NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);

        $this->get("/email/preferencias/{$ana->id}")->assertForbidden();
        $this->post("/email/preferencias/{$ana->id}", ['topics' => ['news']])->assertForbidden();

        // A assinatura da Ana nao serve para o id do Rui.
        $swapped = str_replace("/preferencias/{$ana->id}", "/preferencias/{$rui->id}", $this->path($ana));
        $this->get($swapped)->assertForbidden();

        $this->get($this->path($ana))->assertOk();
    }

    public function test_page_shows_masked_email_and_current_topics(): void
    {
        $ana = NewsletterSubscription::factory()->withTopics(['news', 'promos'])->create(['email' => 'ana@exemplo.pt']);

        $this->get($this->path($ana))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/newsletter/preferences')
                ->where('email', 'a***@exemplo.pt')
                ->where('topics', ['news', 'promos'])
                ->where('allTopics', NewsletterTopics::ALL)
                ->missing('status')
                ->where('outcome', null));
    }

    public function test_a_legacy_subscription_shows_only_the_monthly_topic(): void
    {
        $ana = NewsletterSubscription::factory()->legacy()->create();

        $this->get($this->path($ana))
            ->assertInertia(fn (Assert $page) => $page->where('topics', ['monthly']));
    }

    public function test_saving_topics_updates_the_subscription(): void
    {
        $ana = NewsletterSubscription::factory()->legacy()->create();

        $this->post($this->path($ana), ['topics' => ['promos', 'x', 'news']])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('outcome', 'saved')
                ->where('topics', ['news', 'promos']));

        $ana->refresh();
        $this->assertSame(['news', 'promos'], $ana->topics);
        $this->assertSame(2, $ana->consent_version);
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $ana->status);
    }

    public function test_saving_no_topics_unsubscribes(): void
    {
        $ana = NewsletterSubscription::factory()->create();

        $this->post($this->path($ana))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('outcome', 'left_newsletter')->where('topics', []));

        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $ana->refresh()->status);
    }

    public function test_leave_everything_also_opts_out_the_customer_account(): void
    {
        $ana = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $customer = User::factory()->create(['email' => 'Ana@Exemplo.pt', 'marketing_opt_out_at' => null]);
        $staff = User::factory()->create(['email' => 'ana@exemplo.pt', 'is_admin' => true, 'marketing_opt_out_at' => null]);
        $other = User::factory()->create(['email' => 'rui@exemplo.pt', 'marketing_opt_out_at' => null]);

        $this->post($this->path($ana), ['leave_all' => '1', 'topics' => ['news']])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('outcome', 'left_all'));

        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $ana->refresh()->status);
        $this->assertNotNull($customer->refresh()->marketing_opt_out_at);
        $this->assertNull($staff->refresh()->marketing_opt_out_at);
        $this->assertNull($other->refresh()->marketing_opt_out_at);
    }

    public function test_leave_everything_keeps_the_first_opt_out_date(): void
    {
        $ana = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'marketing_opt_out_at' => '2026-01-05 10:00:00']);

        $this->post($this->path($ana), ['leave_all' => '1'])->assertOk();

        $this->assertSame('2026-01-05 10:00:00', $customer->refresh()->marketing_opt_out_at?->format('Y-m-d H:i:s'));
    }

    public function test_an_unsubscribed_person_who_chooses_topics_gets_a_confirmation_email(): void
    {
        Mail::fake();
        $ana = NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'ana@exemplo.pt']);

        $this->post($this->path($ana), ['topics' => ['news']])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('outcome', 'confirmation_sent'));

        // O link assinado nao da consentimento sozinho: fica por confirmar.
        $ana->refresh();
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $ana->status);
        $this->assertSame(['news'], $ana->topics);
        $this->assertNull($ana->confirmed_at);
        Mail::assertQueued(NewsletterConfirmationMail::class, fn ($mail): bool => $mail->hasTo('ana@exemplo.pt'));
    }

    public function test_a_former_waitlist_person_who_comes_back_gets_the_plain_confirmation(): void
    {
        // Saiu depois de entrar pela lista de espera: ao voltar pelo centro de
        // preferencias recebe a confirmacao normal, e nao o convite "A loja
        // abriu". A fonte passa a ser a desta pagina.
        Mail::fake();
        $ana = NewsletterSubscription::factory()->unsubscribed()->create([
            'email' => 'ana@exemplo.pt',
            'source' => NewsletterSubscription::SOURCE_WAITLIST,
        ]);

        $this->post($this->path($ana), ['topics' => ['news']])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('outcome', 'confirmation_sent'));

        Mail::assertQueued(NewsletterConfirmationMail::class, fn ($mail): bool => $mail->hasTo('ana@exemplo.pt'));
        Mail::assertNotQueued(NewsletterInviteMail::class);
        $this->assertSame(NewsletterSubscription::SOURCE_PREFERENCES, $ana->refresh()->source);
    }

    public function test_new_topics_inside_the_cooldown_are_saved_without_a_second_email_or_a_new_secret(): void
    {
        Mail::fake();
        $ana = NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'ana@exemplo.pt']);

        $this->post($this->path($ana), ['topics' => ['news', 'promos']])->assertOk();
        $hash = $ana->fresh()->confirmation_token_hash;
        $token = '';
        Mail::assertQueued(NewsletterConfirmationMail::class, function ($mail) use (&$token): bool {
            $token = basename($mail->confirmUrl);

            return true;
        });

        $this->travel(5)->minutes();
        $this->post($this->path($ana), ['topics' => ['news']])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('outcome', 'confirmation_sent'));

        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
        $ana->refresh();
        $this->assertSame(['news'], $ana->topics);
        $this->assertSame($hash, $ana->confirmation_token_hash);

        // O link do primeiro email confirma, com os temas da segunda escolha.
        $this->post("/newsletter/confirmar/{$token}")->assertOk();
        $ana->refresh();
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $ana->status);
        $this->assertSame(['news'], $ana->topics);
    }

    public function test_a_request_without_topics_inside_the_cooldown_keeps_the_chosen_ones(): void
    {
        Mail::fake();
        $subscriptions = app(Subscriptions::class);

        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER, null, ['news']);
        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);

        $this->assertSame(['news'], NewsletterSubscription::query()->sole()->topics);
        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
    }

    public function test_a_pending_person_who_chooses_nothing_gets_no_email_and_stays_unsubscribed_state(): void
    {
        Mail::fake();
        $ana = NewsletterSubscription::factory()->pending()->create();

        $this->post($this->path($ana))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('outcome', 'left_newsletter'));

        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $ana->refresh()->status);
        Mail::assertNothingQueued();
    }

    public function test_update_topics_leaves_a_non_confirmed_subscription_alone(): void
    {
        $pending = NewsletterSubscription::factory()->pending()->create();
        $gone = NewsletterSubscription::factory()->unsubscribed()->create();

        app(Subscriptions::class)->updateTopics($pending, ['promos']);
        app(Subscriptions::class)->updateTopics($gone, ['promos']);

        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $pending->refresh()->status);
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $gone->refresh()->status);
        $this->assertSame(NewsletterTopics::ALL, $gone->topics);
    }

    public function test_the_signature_and_not_csrf_guard_the_post(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $ana = NewsletterSubscription::factory()->create();

        $this->post($this->path($ana), ['topics' => ['news']])->assertOk();
    }

    public function test_preferences_routes_are_throttled(): void
    {
        $ana = NewsletterSubscription::factory()->create();

        for ($i = 0; $i < 30; $i++) {
            $this->get($this->path($ana))->assertOk();
        }

        $this->get($this->path($ana))->assertStatus(429);
    }

    public function test_the_unsubscribe_routes_share_the_limiter(): void
    {
        $ana = NewsletterSubscription::factory()->create();
        $url = app(Subscriptions::class)->unsubscribeUrl($ana);
        $path = (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

        for ($i = 0; $i < 30; $i++) {
            $this->get($path)->assertOk();
        }

        $this->get($path)->assertStatus(429);
    }

    public function test_the_one_click_unsubscribe_post_is_never_throttled(): void
    {
        $ana = NewsletterSubscription::factory()->create();
        $url = app(Subscriptions::class)->unsubscribeUrl($ana);
        $path = (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

        // O RFC 8058 chega de IPs partilhados dos fornecedores de email.
        for ($i = 0; $i < 31; $i++) {
            $this->post($path)->assertOk();
        }
    }
}
