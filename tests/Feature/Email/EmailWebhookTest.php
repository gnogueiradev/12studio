<?php

namespace Tests\Feature\Email;

use App\Email\EmailFamily;
use App\Email\Suppressions;
use App\Models\EmailSuppression;
use App\Models\OutboundEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EmailWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'segredo-de-teste-com-trinta-e-dois-caracteres';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.brevo.webhook_secret' => self::SECRET]);
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function hook(array $payload, string $secret = self::SECRET): TestResponse
    {
        return $this->postJson('/webhooks/email/'.$secret, $payload);
    }

    public function test_a_wrong_or_missing_secret_is_404(): void
    {
        $payload = ['event' => 'hard_bounce', 'email' => 'ana@x.pt'];

        $this->hook($payload, 'errado')->assertNotFound();

        config(['services.brevo.webhook_secret' => '']);
        $this->hook($payload, 'errado')->assertNotFound();
        $this->hook($payload, '0')->assertNotFound();

        config(['services.brevo.webhook_secret' => null]);
        $this->hook($payload, 'errado')->assertNotFound();

        $this->assertSame(0, EmailSuppression::query()->count());
    }

    public function test_a_short_configured_secret_closes_the_door(): void
    {
        // Revisao de seguranca de 2026-12-10: o segredo e a unica coisa que
        // guarda o caminho; um curto adivinhava-se. Nem o certo entra.
        config(['services.brevo.webhook_secret' => 'curto']);

        $this->hook(['event' => 'hard_bounce', 'email' => 'ana@x.pt'], 'curto')->assertNotFound();

        $this->assertSame(0, EmailSuppression::query()->count());
    }

    public function test_a_hard_bounce_suppresses_and_marks_the_sent_email(): void
    {
        $mail = OutboundEmail::factory()->create([
            'email' => 'ana@x.pt',
            'status' => OutboundEmail::STATUS_SENT,
            'provider_message_id' => '201798300811.5787683@relay.domain.com',
        ]);
        $other = OutboundEmail::factory()->create([
            'status' => OutboundEmail::STATUS_SENT,
            'provider_message_id' => 'outro@relay.domain.com',
        ]);

        $this->hook([
            'event' => 'hard_bounce',
            'email' => 'Ana@X.pt',
            'message-id' => '<201798300811.5787683@relay.domain.com>',
        ])->assertOk();

        $this->assertSame('hard_bounce', $mail->fresh()->problem);
        $this->assertNull($other->fresh()->problem);
        $this->assertSame(EmailSuppression::REASON_HARD_BOUNCE, (new Suppressions)->reasonFor('ana@x.pt'));
        $this->assertSame('brevo', EmailSuppression::query()->first()->source);
    }

    public function test_invalid_email_counts_as_a_hard_bounce(): void
    {
        $mail = OutboundEmail::factory()->create(['email' => 'ana@x.pt', 'provider_message_id' => 'abc@relay']);

        $this->hook(['event' => 'invalid_email', 'email' => 'ana@x.pt', 'message-id' => 'abc@relay'])->assertOk();

        $this->assertSame('hard_bounce', $mail->fresh()->problem);
        $this->assertSame(EmailSuppression::REASON_HARD_BOUNCE, (new Suppressions)->reasonFor('ana@x.pt'));
    }

    public function test_a_spam_complaint_suppresses_as_complaint(): void
    {
        $mail = OutboundEmail::factory()->create(['email' => 'ana@x.pt', 'provider_message_id' => 'abc@relay']);

        $this->hook(['event' => 'spam', 'email' => 'ana@x.pt', 'message-id' => '<abc@relay>'])->assertOk();

        $this->assertSame('complaint', $mail->fresh()->problem);
        $this->assertSame(EmailSuppression::REASON_COMPLAINT, (new Suppressions)->reasonFor('ana@x.pt'));

        $suppressions = new Suppressions;
        $this->assertFalse($suppressions->blocks('ana@x.pt', EmailFamily::TRANSACTIONAL));
        $this->assertTrue($suppressions->blocks('ana@x.pt', EmailFamily::MARKETING));
    }

    public function test_an_unknown_message_id_still_suppresses_by_address(): void
    {
        $this->hook(['event' => 'hard_bounce', 'email' => 'ana@x.pt', 'message-id' => 'nao-existe@relay'])->assertOk();
        $this->hook(['event' => 'hard_bounce', 'email' => 'bia@x.pt'])->assertOk();

        $suppressions = new Suppressions;
        $this->assertTrue($suppressions->blocks('ana@x.pt', EmailFamily::TRANSACTIONAL));
        $this->assertTrue($suppressions->blocks('bia@x.pt', EmailFamily::TRANSACTIONAL));
    }

    public function test_soft_bounces_blocked_and_unknown_events_change_nothing(): void
    {
        $mail = OutboundEmail::factory()->create(['email' => 'ana@x.pt', 'provider_message_id' => 'abc@relay']);

        foreach (['soft_bounce', 'blocked', 'unsubscribed', 'delivered', 'opened', 'qualquer_coisa'] as $event) {
            $this->hook(['event' => $event, 'email' => 'ana@x.pt', 'message-id' => 'abc@relay'])->assertOk();
        }

        $this->assertSame(0, EmailSuppression::query()->count());
        $this->assertNull($mail->fresh()->problem);
    }

    public function test_a_repeated_event_is_harmless(): void
    {
        OutboundEmail::factory()->create(['email' => 'ana@x.pt', 'provider_message_id' => 'abc@relay']);
        $payload = ['event' => 'hard_bounce', 'email' => 'ana@x.pt', 'message-id' => 'abc@relay'];

        $this->hook($payload)->assertOk();
        $this->hook($payload)->assertOk();

        $this->assertSame(1, EmailSuppression::query()->count());
    }

    public function test_a_complaint_is_not_overwritten_by_a_hard_bounce(): void
    {
        $mail = OutboundEmail::factory()->create(['email' => 'ana@x.pt', 'provider_message_id' => 'abc@relay', 'problem' => 'hard_bounce']);

        $this->hook(['event' => 'spam', 'email' => 'ana@x.pt', 'message-id' => 'abc@relay'])->assertOk();
        $this->assertSame('complaint', $mail->fresh()->problem);

        $this->hook(['event' => 'hard_bounce', 'email' => 'ana@x.pt', 'message-id' => 'abc@relay'])->assertOk();
        $this->assertSame('complaint', $mail->fresh()->problem);
    }

    public function test_only_the_recipients_own_email_is_marked(): void
    {
        $theirs = OutboundEmail::factory()->create(['email' => 'outra@x.pt', 'provider_message_id' => 'abc@relay']);
        $mine = OutboundEmail::factory()->create(['email' => 'ana@x.pt', 'provider_message_id' => 'abc@relay']);

        $this->hook(['event' => 'hard_bounce', 'email' => 'Ana@X.pt', 'message-id' => 'abc@relay'])->assertOk();

        $this->assertNull($theirs->fresh()->problem);
        $this->assertSame('hard_bounce', $mine->fresh()->problem);

        $long = str_repeat('a', 256);
        $bia = OutboundEmail::factory()->create(['email' => 'bia@x.pt', 'provider_message_id' => $long]);
        $this->hook(['event' => 'hard_bounce', 'email' => 'bia@x.pt', 'message-id' => $long])->assertOk();
        $this->assertNull($bia->fresh()->problem);
        $this->assertTrue((new Suppressions)->blocks('bia@x.pt', EmailFamily::TRANSACTIONAL));
    }

    public function test_a_list_of_events_and_malformed_bodies_are_accepted(): void
    {
        $this->hook([
            ['event' => 'hard_bounce', 'email' => 'ana@x.pt'],
            'lixo',
            ['event' => ['x'], 'email' => 'bia@x.pt'],
            ['event' => 'spam', 'email' => ['x']],
            ['event' => 'spam', 'email' => '   '],
            ['event' => 'spam', 'email' => 'cris@x.pt', 'message-id' => ['x']],
        ])->assertOk();

        $this->assertSame(2, EmailSuppression::query()->count());

        $this->call('POST', '/webhooks/email/'.self::SECRET, [], [], [], ['CONTENT_TYPE' => 'application/json'], 'isto nao e json')
            ->assertOk();
    }

    public function test_the_address_never_reaches_the_log(): void
    {
        $lines = [];
        Log::spy();
        Log::shouldReceive('info', 'warning', 'error', 'notice', 'debug')->andReturnUsing(
            function (string $message, array $context = []) use (&$lines): void {
                $lines[] = $message.json_encode($context);
            }
        );

        $this->hook(['event' => 'hard_bounce', 'email' => 'segredo.ana@x.pt', 'message-id' => 'abc@relay'])->assertOk();
        $this->hook(['event' => 'spam', 'email' => 'segredo.ana@x.pt'])->assertOk();

        $this->assertNotEmpty($lines);
        foreach ($lines as $line) {
            $this->assertStringNotContainsString('segredo.ana', $line);
        }
    }
}
