<?php

namespace Tests\Feature\Newsletter;

use App\Mail\NewsletterConfirmationMail;
use App\Mail\NewsletterInviteMail;
use App\Models\NewsletterSubscription;
use App\Models\User;
use App\Newsletter\Subscriptions;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * As inscricoes na newsletter: um email provado inscreve-se logo; um por
 * provar fica pendente e recebe o link de confirmacao.
 */
class SubscriptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_verified_email_is_confirmed_at_once(): void
    {
        $user = User::factory()->create();

        $subscription = app(Subscriptions::class)->subscribeVerified('ana@exemplo.pt', NewsletterSubscription::SOURCE_GOOGLE, $user);

        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);
        $this->assertNotNull($subscription->confirmed_at);
        $this->assertSame(2, $subscription->consent_version);
        $this->assertSame('google', $subscription->source);
        $this->assertSame($user->id, $subscription->user_id);
        $this->assertTrue(app(Subscriptions::class)->isSubscribed('ana@exemplo.pt'));
    }

    public function test_a_verified_email_comes_back_after_unsubscribing(): void
    {
        NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'ana@exemplo.pt']);

        $subscription = app(Subscriptions::class)->subscribeVerified('ana@exemplo.pt', NewsletterSubscription::SOURCE_ACCOUNT);

        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);
        $this->assertNull($subscription->unsubscribed_at);
        $this->assertSame(1, NewsletterSubscription::query()->count());
    }

    public function test_a_request_is_pending_and_mails_a_confirmation(): void
    {
        Mail::fake();

        app(Subscriptions::class)->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_LOGIN_LINK);

        $subscription = NewsletterSubscription::query()->firstOrFail();
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $subscription->status);
        $this->assertNull($subscription->confirmed_at);
        $this->assertNotNull($subscription->confirmation_sent_at);

        $url = '';
        Mail::assertQueued(NewsletterConfirmationMail::class, function (NewsletterConfirmationMail $mail) use (&$url): bool {
            $url = $mail->confirmUrl;

            return $mail->hasTo('ana@exemplo.pt');
        });

        // So o sha256 do segredo fica na BD, nunca o segredo.
        $token = basename($url);
        $this->assertSame(64, strlen($token));
        $this->assertSame(hash('sha256', $token), $subscription->confirmation_token_hash);
        $this->assertStringContainsString('/newsletter/confirmar/', $url);
    }

    public function test_a_request_for_a_confirmed_email_does_nothing(): void
    {
        Mail::fake();
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);

        app(Subscriptions::class)->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_LOGIN_LINK);

        Mail::assertNothingQueued();
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, NewsletterSubscription::query()->firstOrFail()->status);
    }

    public function test_a_new_request_replaces_the_secret(): void
    {
        Mail::fake();

        app(Subscriptions::class)->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_LOGIN_LINK);
        $first = NewsletterSubscription::query()->firstOrFail()->confirmation_token_hash;
        $this->travel(Subscriptions::RESEND_COOLDOWN_MINUTES + 1)->minutes();
        app(Subscriptions::class)->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_LOGIN_LINK);

        $this->assertNotSame($first, NewsletterSubscription::query()->firstOrFail()->confirmation_token_hash);
        $this->assertSame(1, NewsletterSubscription::query()->count());
    }

    public function test_emails_are_stored_in_lowercase(): void
    {
        Mail::fake();

        app(Subscriptions::class)->request('Ana@X.pt ', NewsletterSubscription::SOURCE_LOGIN_LINK);
        app(Subscriptions::class)->subscribeVerified(' ANA@x.PT', NewsletterSubscription::SOURCE_ACCOUNT);

        $this->assertSame(['ana@x.pt'], NewsletterSubscription::query()->pluck('email')->all());
    }

    public function test_pending_subscriptions_are_pruned_after_30_days(): void
    {
        $old = NewsletterSubscription::factory()->pending()->create([
            'created_at' => now()->subDays(31),
            'confirmation_sent_at' => now()->subDays(31),
        ]);
        $recent = NewsletterSubscription::factory()->pending()->create([
            'created_at' => now()->subDays(29),
            'confirmation_sent_at' => now()->subDays(29),
        ]);
        $confirmed = NewsletterSubscription::factory()->create(['created_at' => now()->subDays(90)]);

        $ids = (new NewsletterSubscription)->prunable()->pluck('id')->all();

        $this->assertSame([$old->id], $ids);
        $this->assertNotContains($recent->id, $ids);
        $this->assertNotContains($confirmed->id, $ids);
    }

    public function test_a_renewed_pending_request_is_not_pruned(): void
    {
        $renewed = NewsletterSubscription::factory()->unsubscribed()->create([
            'email' => 'ana@exemplo.pt',
            'created_at' => now()->subDays(40),
        ]);

        Mail::fake();
        app(Subscriptions::class)->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_PURCHASE);

        $stale = NewsletterSubscription::factory()->pending()->create(['confirmation_sent_at' => now()->subDays(31)]);

        $ids = (new NewsletterSubscription)->prunable()->pluck('id')->all();

        $this->assertNotContains($renewed->id, $ids);
        $this->assertSame([$stale->id], $ids);

        $this->artisan('model:prune', ['--model' => NewsletterSubscription::class])->assertSuccessful();

        $this->assertNotNull($renewed->fresh());
        $this->assertNull($stale->fresh());
    }

    /**
     * Dois primeiros pedidos com o mesmo email ao mesmo tempo: o outro insere
     * a linha entre o "procura" e o "insere" deste. Sem excecao (a
     * QueryException leva o email nos bindings ao Discord) e sem segunda linha.
     */
    private function anotherRequestInsertsFirst(string $email, string $status): void
    {
        $raced = false;
        NewsletterSubscription::creating(function () use (&$raced, $email, $status): void {
            if ($raced) {
                return;
            }

            $raced = true;
            NewsletterSubscription::withoutEvents(fn () => NewsletterSubscription::factory()->create([
                'email' => $email,
                'status' => $status,
                'source' => NewsletterSubscription::SOURCE_PURCHASE,
                'confirmed_at' => $status === NewsletterSubscription::STATUS_CONFIRMED ? now() : null,
                'confirmation_sent_at' => $status === NewsletterSubscription::STATUS_PENDING ? now()->subHour() : null,
            ]));
        });
    }

    public function test_a_verified_email_racing_a_first_insert_finds_the_other_row(): void
    {
        $this->anotherRequestInsertsFirst('ana@exemplo.pt', NewsletterSubscription::STATUS_PENDING);
        $user = User::factory()->create();

        $subscription = app(Subscriptions::class)->subscribeVerified('Ana@Exemplo.pt', NewsletterSubscription::SOURCE_GOOGLE, $user);

        $this->assertSame(1, NewsletterSubscription::query()->count());
        $this->assertTrue($subscription->exists);
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->fresh()->status);
        $this->assertSame($user->id, $subscription->fresh()->user_id);
    }

    public function test_a_request_racing_a_first_insert_finds_the_other_row(): void
    {
        Mail::fake();
        $this->anotherRequestInsertsFirst('ana@exemplo.pt', NewsletterSubscription::STATUS_PENDING);

        app(Subscriptions::class)->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_LOGIN_LINK);

        $subscription = NewsletterSubscription::query()->sole();
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $subscription->status);
        $this->assertNotNull($subscription->confirmation_token_hash);
        Mail::assertQueued(NewsletterConfirmationMail::class, 1);
    }

    public function test_a_request_racing_a_verified_insert_sends_nothing(): void
    {
        Mail::fake();
        $this->anotherRequestInsertsFirst('ana@exemplo.pt', NewsletterSubscription::STATUS_CONFIRMED);

        app(Subscriptions::class)->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_PURCHASE);

        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, NewsletterSubscription::query()->sole()->status);
        Mail::assertNothingQueued();
    }

    /**
     * Levam o segredo da confirmacao (7 dias) em claro: a fila e o
     * failed_jobs guardam-no encriptado. E uma so tentativa: um timeout
     * depois do DATA pode ter entregado, e repetir era mandar outra vez.
     */
    public function test_the_confirmation_and_invite_mails_are_encrypted_and_tried_once(): void
    {
        foreach ([new NewsletterConfirmationMail('https://12studio.test/c/x'), new NewsletterInviteMail('https://12studio.test/c/x')] as $mail) {
            $this->assertInstanceOf(ShouldBeEncrypted::class, $mail);
            $this->assertSame(1, $mail->tries);
        }
    }
}
