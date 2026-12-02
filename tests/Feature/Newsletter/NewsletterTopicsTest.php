<?php

namespace Tests\Feature\Newsletter;

use App\Mail\NewsletterConfirmationMail;
use App\Models\NewsletterSubscription;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Os temas da newsletter e o consentimento v2: uma inscricao v1 (sem temas)
 * so aceitou o resumo mensal; uma nova aceita os quatro, ou os que escolher.
 */
class NewsletterTopicsTest extends TestCase
{
    use RefreshDatabase;

    private function subscriptions(): Subscriptions
    {
        return app(Subscriptions::class);
    }

    public function test_the_topics_are_four_in_a_fixed_order(): void
    {
        $this->assertSame(['monthly', 'news', 'promos', 'reminders'], NewsletterTopics::ALL);
        $this->assertSame(['monthly'], NewsletterTopics::LEGACY);
        $this->assertSame(['monthly', 'reminders'], NewsletterTopics::normalize(['reminders', 'x', 'monthly', 'reminders']));
        $this->assertSame([], NewsletterTopics::normalize([]));

        foreach (NewsletterTopics::ALL as $topic) {
            $this->assertNotSame($topic, NewsletterTopics::label($topic));
        }
    }

    public function test_v1_subscriptions_accept_only_the_monthly_topic(): void
    {
        $subscription = NewsletterSubscription::factory()->create(['consent_version' => 1, 'topics' => null]);

        $this->assertSame(['monthly'], $subscription->topicList());
        $this->assertTrue($subscription->accepts(NewsletterTopics::MONTHLY));
        $this->assertFalse($subscription->accepts('news'));
        $this->assertFalse($subscription->accepts(NewsletterTopics::REMINDERS));
    }

    public function test_new_requests_record_consent_v2_and_all_topics(): void
    {
        Mail::fake();

        $this->subscriptions()->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);

        $subscription = NewsletterSubscription::query()->where('email', 'ana@exemplo.pt')->sole();
        $this->assertSame(2, $subscription->consent_version);
        $this->assertSame(NewsletterTopics::ALL, $subscription->topics);
        $this->assertSame('footer', $subscription->source);

        $this->subscriptions()->request('rui@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER, null, ['news', 'x', 'news']);

        $this->assertSame(['news'], NewsletterSubscription::query()->where('email', 'rui@exemplo.pt')->sole()->topics);

        // Os mesmos temas a quem o email ja esta provado.
        $verified = $this->subscriptions()->subscribeVerified('eva@exemplo.pt', NewsletterSubscription::SOURCE_ACCOUNT);
        $this->assertSame(2, $verified->consent_version);
        $this->assertSame(NewsletterTopics::ALL, $verified->refresh()->topics);

        // Quem tinha saido e volta grava os temas do pedido novo.
        NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'saiu@exemplo.pt', 'consent_version' => 1, 'topics' => null]);
        $back = $this->subscriptions()->subscribeVerified('saiu@exemplo.pt', NewsletterSubscription::SOURCE_ACCOUNT, null, ['promos']);
        $this->assertSame(['promos'], $back->refresh()->topics);
        $this->assertSame(2, $back->consent_version);
    }

    public function test_a_confirmed_subscription_keeps_its_topics_on_a_new_request(): void
    {
        Mail::fake();
        $subscription = NewsletterSubscription::factory()->create([
            'email' => 'ana@exemplo.pt',
            'consent_version' => 1,
            'topics' => null,
        ]);

        $this->subscriptions()->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER);
        $this->subscriptions()->subscribeVerified('ana@exemplo.pt', NewsletterSubscription::SOURCE_ACCOUNT, null, ['news']);

        $subscription->refresh();
        $this->assertNull($subscription->topics);
        $this->assertSame(1, $subscription->consent_version);
        $this->assertSame(['monthly'], $subscription->topicList());
        Mail::assertNothingQueued();
    }

    public function test_an_explicit_empty_list_means_all_topics(): void
    {
        Mail::fake();

        $this->subscriptions()->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER, null, []);
        $verified = $this->subscriptions()->subscribeVerified('rui@exemplo.pt', NewsletterSubscription::SOURCE_ACCOUNT, null, []);

        $this->assertSame(NewsletterTopics::ALL, NewsletterSubscription::query()->where('email', 'ana@exemplo.pt')->sole()->topics);
        $this->assertSame(NewsletterTopics::ALL, $verified->refresh()->topics);
    }

    public function test_a_pending_request_keeps_its_topics_after_confirming(): void
    {
        Mail::fake();
        $this->subscriptions()->request('ana@exemplo.pt', NewsletterSubscription::SOURCE_FOOTER, null, ['news']);

        $token = '';
        Mail::assertQueued(NewsletterConfirmationMail::class, function ($mail) use (&$token): bool {
            $token = basename($mail->confirmUrl);

            return true;
        });

        $this->subscriptions()->confirm($token);

        $subscription = NewsletterSubscription::query()->where('email', 'ana@exemplo.pt')->sole();
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);
        $this->assertSame(['news'], $subscription->topics);
    }

    public function test_update_topics_with_an_empty_list_unsubscribes(): void
    {
        $subscription = NewsletterSubscription::factory()->create(['consent_version' => 1, 'topics' => null]);

        $this->subscriptions()->updateTopics($subscription, ['reminders', 'x', 'news']);

        $subscription->refresh();
        $this->assertSame(['news', 'reminders'], $subscription->topics);
        $this->assertSame(2, $subscription->consent_version);
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);

        $this->subscriptions()->updateTopics($subscription, ['x']);

        $subscription->refresh();
        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $subscription->status);
        $this->assertNotNull($subscription->unsubscribed_at);
    }
}
