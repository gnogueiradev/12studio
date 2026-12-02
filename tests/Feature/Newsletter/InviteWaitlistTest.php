<?php

namespace Tests\Feature\Newsletter;

use App\Mail\NewsletterConfirmationMail;
use App\Mail\NewsletterInviteMail;
use App\Models\NewsletterSubscription;
use App\Models\NotifySubscription;
use App\Newsletter\NewsletterTopics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * O convite unico a lista da pagina "em breve".
 */
class InviteWaitlistTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_waitlist_email_gets_one_invite(): void
    {
        Mail::fake();
        $entry = NotifySubscription::factory()->create(['email' => 'ana@exemplo.pt']);

        $this->artisan('newsletter:invite-waitlist')->assertSuccessful();

        $this->assertNotNull($entry->refresh()->invited_at);
        $this->assertDatabaseHas('newsletter_subscriptions', [
            'email' => 'ana@exemplo.pt',
            'status' => NewsletterSubscription::STATUS_PENDING,
            'source' => NewsletterSubscription::SOURCE_WAITLIST,
        ]);
        Mail::assertQueued(NewsletterInviteMail::class, 1);
        Mail::assertNotQueued(NewsletterConfirmationMail::class);
    }

    public function test_confirming_the_invite_keeps_every_topic_but_the_reminders(): void
    {
        // A lista de espera pediu novidades da loja, nao lembretes de compras.
        Mail::fake();
        NotifySubscription::factory()->create(['email' => 'ana@exemplo.pt']);

        $this->artisan('newsletter:invite-waitlist')->assertSuccessful();

        $token = '';
        Mail::assertQueued(NewsletterInviteMail::class, function (NewsletterInviteMail $mail) use (&$token): bool {
            $token = basename($mail->confirmUrl);

            return true;
        });
        $this->post("/newsletter/confirmar/{$token}")->assertOk();

        $subscription = NewsletterSubscription::query()->sole();
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);
        $this->assertSame([NewsletterTopics::MONTHLY, NewsletterTopics::NEWS, NewsletterTopics::PROMOS], $subscription->topics);
        $this->assertFalse($subscription->accepts(NewsletterTopics::REMINDERS));
    }

    public function test_running_again_invites_nobody_twice(): void
    {
        Mail::fake();
        NotifySubscription::factory()->create(['email' => 'ana@exemplo.pt']);

        $this->artisan('newsletter:invite-waitlist')->assertSuccessful();
        NewsletterSubscription::query()->delete();
        $this->artisan('newsletter:invite-waitlist')->assertSuccessful();

        Mail::assertQueued(NewsletterInviteMail::class, 1);
        $this->assertDatabaseCount('newsletter_subscriptions', 0);
    }

    public function test_subscribed_or_unsubscribed_emails_are_not_invited(): void
    {
        Mail::fake();
        NewsletterSubscription::factory()->create(['email' => 'a@exemplo.pt', 'status' => NewsletterSubscription::STATUS_CONFIRMED]);
        NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'b@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'c@exemplo.pt', 'status' => NewsletterSubscription::STATUS_PENDING]);
        foreach (['a', 'b', 'c'] as $name) {
            NotifySubscription::factory()->create(['email' => "{$name}@exemplo.pt"]);
        }

        $this->artisan('newsletter:invite-waitlist')->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertSame(3, NotifySubscription::query()->whereNull('invited_at')->count());
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, NewsletterSubscription::query()->where('email', 'b@exemplo.pt')->value('status'));
    }

    public function test_the_limit_and_dry_run(): void
    {
        Mail::fake();
        foreach (['a', 'b', 'c'] as $name) {
            NotifySubscription::factory()->create(['email' => "{$name}@exemplo.pt"]);
        }

        $this->artisan('newsletter:invite-waitlist', ['--dry-run' => true, '--limit' => 2])
            ->expectsOutputToContain('2')
            ->doesntExpectOutputToContain('exemplo.pt')
            ->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertDatabaseCount('newsletter_subscriptions', 0);
        $this->assertSame(3, NotifySubscription::query()->whereNull('invited_at')->count());

        $this->artisan('newsletter:invite-waitlist', ['--limit' => 2])
            ->doesntExpectOutputToContain('exemplo.pt')
            ->assertSuccessful();

        Mail::assertQueued(NewsletterInviteMail::class, 2);
        $this->assertSame(['c@exemplo.pt'], NotifySubscription::query()->whereNull('invited_at')->pluck('email')->all());
    }

    public function test_the_invite_says_the_store_opened_and_has_the_confirm_button(): void
    {
        $html = (new NewsletterInviteMail('https://loja.test/newsletter/confirmar/abc'))->render();

        $this->assertStringContainsString('A loja abriu', $html);
        $this->assertStringContainsString('escolhes os temas', $html);
        $this->assertStringContainsString('https://loja.test/newsletter/confirmar/abc', $html);
        $this->assertStringContainsString('Sem este clique', $html);
        $this->assertStringNotContainsStringIgnoringCase('desconto', $html);
    }
}
