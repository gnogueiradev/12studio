<?php

namespace Tests\Feature\Newsletter;

use App\Mail\NewsletterConfirmationMail;
use App\Models\NewsletterSubscription;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A inscricao no rodape da montra: porta publica, sem conta. A resposta e
 * sempre a mesma, para que nao diga quem ja esta inscrito.
 */
class NewsletterSignupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'email' => 'ana@exemplo.pt',
            'consent' => true,
            'website' => '',
            'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
            ...$overrides,
        ];
    }

    public function test_signup_sends_a_confirmation_and_creates_a_pending_v2_subscription(): void
    {
        $this->from('/')->post('/newsletter', $this->payload(['email' => 'Ana@Exemplo.pt ']))
            ->assertRedirect('/')
            ->assertSessionHasNoErrors();

        $subscription = NewsletterSubscription::query()->sole();
        $this->assertSame('ana@exemplo.pt', $subscription->email);
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $subscription->status);
        $this->assertSame(NewsletterSubscription::SOURCE_FOOTER, $subscription->source);
        $this->assertSame(NewsletterSubscription::CONSENT_VERSION, $subscription->consent_version);
        $this->assertEqualsCanonicalizing(NewsletterTopics::ALL, $subscription->topics);
        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
        $this->assertNotNull(session('inertia.flash_data.newsletter.signup_done'));
    }

    public function test_signup_works_with_the_store_closed(): void
    {
        // O estado de producao: a montra fechada ("em breve"). O rodape
        // continua a inscrever.
        config(['access.store_open' => false]);

        $this->from('/')->post('/newsletter', $this->payload())
            ->assertRedirect('/')
            ->assertSessionHasNoErrors();

        $subscription = NewsletterSubscription::query()->sole();
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $subscription->status);
        $this->assertSame(NewsletterSubscription::SOURCE_FOOTER, $subscription->source);
        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
    }

    public function test_signup_also_works_under_a_locale_prefix(): void
    {
        $this->from('/en')->post('/en/newsletter', $this->payload())->assertSessionHasNoErrors();

        $this->assertSame(1, NewsletterSubscription::query()->count());
        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
    }

    public function test_signup_requires_the_consent_box(): void
    {
        $this->from('/')->post('/newsletter', $this->payload(['consent' => false]))
            ->assertSessionHasErrors('consent');
        $this->from('/')->post('/newsletter', $this->payload(['consent' => null]))
            ->assertSessionHasErrors('consent');

        $this->assertSame(0, NewsletterSubscription::query()->count());
        Mail::assertNothingQueued();
    }

    public function test_signup_requires_a_valid_email(): void
    {
        $this->from('/')->post('/newsletter', $this->payload(['email' => 'isto-nao-e-email']))
            ->assertSessionHasErrors('email');

        $this->assertSame(0, NewsletterSubscription::query()->count());
    }

    public function test_honeypot_and_too_fast_submissions_pretend_to_succeed(): void
    {
        // Sao mais de 5 pedidos: o limite por minuto tem o seu proprio teste.
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->from('/')->post('/newsletter', $this->payload(['email' => 'real@exemplo.pt']))->assertRedirect('/');
        $answer = session('inertia.flash_data');
        $this->assertNotEmpty($answer);
        NewsletterSubscription::query()->delete();
        Mail::fake();

        $cases = [
            'honeypot' => $this->payload(['website' => 'http://spam.example']),
            'too fast' => $this->payload(['started' => Crypt::encryptString((string) now()->timestamp)]),
            'no token' => $this->payload(['started' => '']),
            'forged token' => $this->payload(['started' => 'lixo']),
            'array honeypot' => $this->payload(['website' => ['x']]),
            'array token' => $this->payload(['started' => ['x']]),
        ];

        foreach ($cases as $label => $payload) {
            $this->from('/')->post('/newsletter', $payload)->assertRedirect('/')->assertSessionHasNoErrors();
            $this->assertSame($answer, session('inertia.flash_data'), $label);
        }

        $this->assertSame(0, NewsletterSubscription::query()->count());
        Mail::assertNothingQueued();
    }

    public function test_an_already_confirmed_email_gets_the_same_answer_and_no_email(): void
    {
        $this->from('/')->post('/newsletter', $this->payload(['email' => 'nova@exemplo.pt']));
        $answer = session('inertia.flash_data');
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        Mail::fake();

        $this->from('/')->post('/newsletter', $this->payload())->assertRedirect('/')->assertSessionHasNoErrors();

        $this->assertSame($answer, session('inertia.flash_data'));
        Mail::assertNothingQueued();
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, NewsletterSubscription::query()->where('email', 'ana@exemplo.pt')->sole()->status);
    }

    public function test_a_pending_email_gets_the_same_answer_and_no_second_email_inside_the_cooldown(): void
    {
        $this->from('/')->post('/newsletter', $this->payload());
        $answer = session('inertia.flash_data');

        $this->from('/')->post('/newsletter', $this->payload())->assertSessionHasNoErrors();

        $this->assertSame($answer, session('inertia.flash_data'));
        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
    }

    public function test_the_answer_never_echoes_the_email(): void
    {
        $this->from('/')->post('/newsletter', $this->payload());

        $this->assertStringNotContainsStringIgnoringCase('ana@exemplo.pt', (string) json_encode(session('inertia.flash_data')));
        $this->assertStringNotContainsStringIgnoringCase('exemplo', (string) json_encode(session('inertia.flash_data')));
    }

    public function test_signup_is_limited_per_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->from('/')->post('/newsletter', $this->payload(['email' => "p{$i}@exemplo.pt"]))->assertRedirect('/');
        }

        $this->from('/')->post('/newsletter', $this->payload(['email' => 'p6@exemplo.pt']))->assertTooManyRequests();
    }

    public function test_signup_is_limited_per_ip_per_day(): void
    {
        for ($i = 0; $i < 20; $i++) {
            // Um minuto de intervalo, para so o limite diario contar.
            $this->travel(61)->seconds();
            $this->from('/')->post('/newsletter', $this->payload(['email' => "d{$i}@exemplo.pt"]))->assertRedirect('/');
        }

        $this->travel(61)->seconds();
        $this->from('/')->post('/newsletter', $this->payload(['email' => 'd21@exemplo.pt']))->assertTooManyRequests();
    }

    public function test_signup_is_limited_per_inbox_per_day_across_aliases_and_ips(): void
    {
        // Os aliases sao a mesma caixa: tres pedidos por dia, venham de onde
        // vierem; o quarto ja nao manda email nenhum.
        foreach (['ana+1@gmail.com', 'a.n.a@gmail.com', 'ANA+x@googlemail.com'] as $i => $email) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.1.0.{$i}"])
                ->from('/')->post('/newsletter', $this->payload(['email' => $email]))->assertRedirect('/');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.9'])
            ->from('/')->post('/newsletter', $this->payload(['email' => 'ana+4@gmail.com']))->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.9'])
            ->from('/')->post('/newsletter', $this->payload(['email' => 'bia@gmail.com']))->assertRedirect('/');

        Mail::assertQueued(NewsletterConfirmationMail::class, 4);
    }

    public function test_a_new_request_keeps_the_record_of_an_unsubscribe(): void
    {
        $subscriptions = app(Subscriptions::class);
        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);
        $subscription = NewsletterSubscription::query()->sole();
        $subscription->forceFill([
            'status' => NewsletterSubscription::STATUS_UNSUBSCRIBED,
            'unsubscribed_at' => now()->subMonth(),
            'confirmation_sent_at' => now()->subMonths(2),
        ])->save();
        $left = $subscription->refresh()->unsubscribed_at;

        // Alguem escreve o email dela no rodape: fica por confirmar, mas a
        // data em que saiu nao se perde.
        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);

        $subscription->refresh();
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $subscription->status);
        $this->assertNotNull($left);
        $this->assertNotNull($subscription->unsubscribed_at);
        $this->assertSame($left->getTimestamp(), $subscription->unsubscribed_at->getTimestamp());
    }

    public function test_a_pending_request_is_not_resent_inside_the_cooldown(): void
    {
        $subscriptions = app(Subscriptions::class);

        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);
        $hash = NewsletterSubscription::query()->sole()->confirmation_token_hash;
        $this->travel(Subscriptions::RESEND_COOLDOWN_MINUTES - 1)->minutes();
        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);

        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
        $this->assertSame($hash, NewsletterSubscription::query()->sole()->confirmation_token_hash);
    }

    public function test_a_pending_request_is_resent_after_the_cooldown(): void
    {
        $subscriptions = app(Subscriptions::class);

        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);
        $hash = NewsletterSubscription::query()->sole()->confirmation_token_hash;
        $this->travel(Subscriptions::RESEND_COOLDOWN_MINUTES + 1)->minutes();
        $subscriptions->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);

        Mail::assertQueued(NewsletterConfirmationMail::class, 2);
        $this->assertNotSame($hash, NewsletterSubscription::query()->sole()->confirmation_token_hash);
    }
}
