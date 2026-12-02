<?php

namespace Tests\Feature\Email;

use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\OutboxDelivery;
use App\Email\Templates\EmailTemplates;
use App\Mail\OrderShippedMail;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\Feature\Newsletter\ScriptedTransport;
use Tests\TestCase;

/**
 * O envio de uma linha da caixa de saida, partilhado pela newsletter e pelas
 * automacoes: reserva, gate, `$check`, `sendNow`, erros e versao do template.
 */
class OutboxDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private ScriptedTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma quarta as 10:00 (Lisboa = UTC em dezembro).
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->transport = new ScriptedTransport;
        Mail::extend('scripted', fn (): ScriptedTransport => $this->transport);
        config([
            'mail.mailers.scripted' => ['transport' => 'scripted'],
            'mail.default' => 'scripted',
        ]);
    }

    private function delivery(): OutboxDelivery
    {
        return app(OutboxDelivery::class);
    }

    private function row(string $email = 'ana@exemplo.pt'): OutboundEmail
    {
        return OutboundEmail::factory()->create([
            'email' => $email,
            'family' => EmailFamily::TRANSACTIONAL,
            'kind' => 'outbox_test',
        ]);
    }

    /**
     * @param  (callable(OutboundEmail): ?string)|null  $check
     * @param  (callable(OutboundEmail): Mailable)|null  $build
     */
    private function deliver(OutboundEmail $row, ?callable $check = null, ?callable $build = null, string $label = 'Teste'): bool
    {
        return $this->delivery()->deliver(
            $row->id,
            fn (OutboundEmail $row): ?string => $check === null ? null : $check($row),
            fn (OutboundEmail $row): Mailable => $build === null ? new OutboxTestMail : $build($row),
            $label,
        );
    }

    private function smtpRefusal(int $code, string $email): UnexpectedResponseException
    {
        // A mensagem traz o email, como os SMTP a serio.
        return new UnexpectedResponseException(
            "Expected response code \"250/251/252\" but got code \"{$code}\", with message \"{$code} 5.1.1 <{$email}>: Recipient address rejected\".",
            $code,
        );
    }

    /** Uma ligacao que caiu depois de o servidor aceitar o DATA. */
    private function timeoutAfterData(string $email): TransportException
    {
        $exception = new TransportException("Connection to smtp timed out while sending to {$email}");
        $exception->appendDebug(implode('', array_map(
            fn (string $line): string => '[2026-12-02T10:00:00.000000+00:00] '.$line.(str_starts_with($line, '<') ? "\r\n" : "\n"),
            [
                '> MAIL FROM:<loja@12studio.pt>',
                '< 250 2.1.0 Ok',
                "> RCPT TO:<{$email}>",
                '< 250 2.1.5 Ok',
                '> DATA',
                '< 354 End data with <CR><LF>.<CR><LF>',
            ],
        )));

        return $exception;
    }

    public function test_a_row_is_claimed_once(): void
    {
        $row = $this->row();
        $builds = 0;
        $build = function () use (&$builds): Mailable {
            $builds++;

            return new OutboxTestMail;
        };

        $this->assertTrue($this->deliver($row, build: $build));
        $this->assertTrue($this->deliver($row, build: $build));

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(1, $builds);
        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_SENT, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertNotNull($row->sent_at);
        $this->assertNotNull($row->provider_message_id);
        $this->assertTrue($this->transport->sent[0]->getHeaders()->has(EmailFamily::OUTBOX_HEADER));
        $this->assertSame('1', $this->transport->sent[0]->getHeaders()->get(EmailFamily::OUTBOX_HEADER)?->getBodyAsString());
    }

    public function test_check_reason_skips_the_row(): void
    {
        $row = $this->row();
        $built = false;

        $handled = $this->deliver(
            $row,
            fn (OutboundEmail $row): string => 'no_longer_applies',
            function () use (&$built): Mailable {
                $built = true;

                return new OutboxTestMail;
            },
        );

        $this->assertTrue($handled);
        $this->assertFalse($built);
        $this->assertSame([], $this->transport->handedOver);
        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame('no_longer_applies', $row->skip_reason);
        $this->assertNull($row->sent_at);
    }

    public function test_a_gate_skip_wins_over_the_check(): void
    {
        $row = OutboundEmail::factory()->create([
            'email' => 'ana@exemplo.pt',
            'family' => EmailFamily::MARKETING,
            'kind' => 'outbox_test',
        ]);
        $checked = false;

        $this->deliver($row, function () use (&$checked): string {
            $checked = true;

            return 'no_longer_applies';
        });

        $this->assertFalse($checked);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $row->refresh()->skip_reason);
    }

    public function test_deferral_gives_the_attempt_back(): void
    {
        // Fora de horas: um email de marketing espera pelas 09:00.
        CarbonImmutable::setTestNow('2026-12-02 21:30:00');
        $subscription = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $row = OutboundEmail::factory()->create([
            'email' => 'ana@exemplo.pt',
            'family' => EmailFamily::MARKETING,
            'kind' => 'outbox_test',
            'newsletter_subscription_id' => $subscription->id,
        ]);

        $this->assertTrue($this->deliver($row));

        $this->assertSame([], $this->transport->handedOver);
        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertNull($row->reserved_at);
        $this->assertNull($row->skip_reason);
        $this->assertSame('2026-12-03 09:00:00', $row->next_attempt_at?->utc()->format('Y-m-d H:i:s'));
    }

    public function test_a_5xx_fails_a_4xx_requeues_and_a_timeout_after_data_is_unknown(): void
    {
        $refused = $this->row('recusado@exemplo.pt');
        $busy = $this->row('ocupado@exemplo.pt');
        $uncertain = $this->row('incerto@exemplo.pt');
        $this->transport->script = [
            $this->smtpRefusal(550, 'recusado@exemplo.pt'),
            $this->smtpRefusal(450, 'ocupado@exemplo.pt'),
            $this->timeoutAfterData('incerto@exemplo.pt'),
        ];

        // Uma recusa de vez deixa seguir; a temporaria e a incerta param a corrida.
        $this->assertTrue($this->deliver($refused));
        $this->assertFalse($this->deliver($busy));
        $this->assertFalse($this->deliver($uncertain));

        $this->assertSame(OutboundEmail::STATUS_FAILED, $refused->refresh()->status);
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $busy->refresh()->status);
        $this->assertSame(1, $busy->attempts);
        $this->assertSame(OutboundEmail::STATUS_UNKNOWN, $uncertain->refresh()->status);
        $this->assertNull($uncertain->sent_at);
        $this->assertSame([], $this->transport->recipients());
    }

    public function test_a_check_that_throws_backs_off_and_gives_up_after_max_attempts(): void
    {
        $row = $this->row();
        $fails = fn (): ?string => throw new RuntimeException('Rebentou para ana@exemplo.pt');

        // Nada saiu: a linha volta a fila daqui a 5 minutos, com a tentativa
        // gasta, e a corrida para.
        $this->assertFalse($this->deliver($row, $fails));

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertNull($row->reserved_at);
        $this->assertSame('2026-12-02 10:05:00', $row->next_attempt_at?->utc()->format('Y-m-d H:i:s'));

        // Um erro que se repete acaba em `failed`, em vez de travar a fila.
        for ($attempt = 2; $attempt <= 5; $attempt++) {
            $this->assertFalse($this->deliver($row, $fails));
        }

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_FAILED, $row->status);
        $this->assertSame(5, $row->attempts);
        $this->assertSame([], $this->transport->recipients());
    }

    public function test_an_error_building_the_mail_fails_the_row_but_not_the_batch(): void
    {
        $row = $this->row();
        $fails = fn (): Mailable => throw new RuntimeException('Rebentou para ana@exemplo.pt');

        // Um erro deste email, nao do servidor: a corrida segue com o proximo.
        $this->assertTrue($this->deliver($row, build: $fails));

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertSame('2026-12-02 10:05:00', $row->next_attempt_at?->utc()->format('Y-m-d H:i:s'));

        for ($attempt = 2; $attempt <= 5; $attempt++) {
            $this->assertTrue($this->deliver($row, build: $fails));
        }

        $this->assertSame(OutboundEmail::STATUS_FAILED, $row->refresh()->status);
        $this->assertSame([], $this->transport->recipients());

        // O proximo sai como sempre.
        $next = $this->row('rui@exemplo.pt');
        $this->assertTrue($this->deliver($next));
        $this->assertSame(['rui@exemplo.pt'], $this->transport->recipients());
    }

    public function test_a_write_that_fails_after_the_claim_never_escapes(): void
    {
        Log::spy();
        Exceptions::fake();
        // A BD bloqueada depois da reserva: nada sai de `sending`.
        DB::statement("CREATE TRIGGER outbox_locked BEFORE UPDATE ON outbound_emails WHEN OLD.status = 'sending' BEGIN SELECT RAISE(ABORT, 'database is locked'); END");

        $checkFails = $this->row('gate@exemplo.pt');
        $skipped = $this->row('salta@exemplo.pt');
        $buildFails = $this->row('monta@exemplo.pt');
        $sent = $this->row('sai@exemplo.pt');

        // O `$check` rebenta, e a linha nao volta a fila.
        $this->assertFalse($this->deliver($checkFails, fn (): ?string => throw new RuntimeException('Rebentou para gate@exemplo.pt')));
        // Saltar nao se grava.
        $this->assertFalse($this->deliver($skipped, fn (): string => 'no_longer_applies'));
        // Um erro a montar o email, e a linha nao volta a fila.
        $this->assertFalse($this->deliver($buildFails, build: fn (): Mailable => throw new RuntimeException('Rebentou para monta@exemplo.pt')));
        // O email saiu, mas o `sent` nao se grava.
        $this->assertFalse($this->deliver($sent));

        $this->assertSame(['sai@exemplo.pt'], $this->transport->recipients());
        foreach ([$checkFails, $skipped, $buildFails, $sent] as $row) {
            // Fica em `sending` ate passar a `unknown`: nunca se repete.
            $this->assertSame(OutboundEmail::STATUS_SENDING, $row->refresh()->status);
            Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'nao se gravou')
                && ($context['delivery_id'] ?? null) === $row->id
                && ($context['exception'] ?? null) === QueryException::class);
        }

        Exceptions::assertNothingReported();
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
            Log::shouldNotHaveReceived($level, fn (...$arguments): bool => str_contains((string) json_encode($arguments), 'exemplo.pt')
                || str_contains((string) json_encode($arguments), 'locked'));
        }
    }

    public function test_a_claim_that_fails_stops_the_batch_and_keeps_the_row_queued(): void
    {
        Log::spy();
        DB::statement("CREATE TRIGGER outbox_locked BEFORE UPDATE ON outbound_emails WHEN OLD.status = 'queued' BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
        $row = $this->row();

        $this->assertFalse($this->deliver($row));

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertSame([], $this->transport->handedOver);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context = []): bool => ($context['delivery_id'] ?? null) === $row->id
            && ($context['exception'] ?? null) === QueryException::class);
    }

    /**
     * Uma corrida de `deliverAll`, em que o email de quem comeca por `falha`
     * rebenta a montar.
     *
     * @param  list<OutboundEmail>  $rows
     */
    private function deliverAll(array $rows): int
    {
        return $this->delivery()->deliverAll(
            array_map(fn (OutboundEmail $row): int => $row->id, $rows),
            fn (): ?string => null,
            fn (OutboundEmail $row): Mailable => str_starts_with($row->email, 'falha')
                ? throw new RuntimeException("Template partido para {$row->email}")
                : new OutboxTestMail,
            'Teste',
        );
    }

    public function test_message_errors_are_reported_once_per_batch_without_addresses(): void
    {
        Exceptions::fake();
        $rows = [
            $this->row('falha1@exemplo.pt'),
            $this->row('ana@exemplo.pt'),
            $this->row('falha2@exemplo.pt'),
            $this->row('rui@exemplo.pt'),
        ];

        // Os erros deste email nao param a corrida.
        $this->assertSame(4, $this->deliverAll($rows));

        $this->assertSame(['ana@exemplo.pt', 'rui@exemplo.pt'], $this->transport->recipients());
        // Um so aviso por corrida, so com a conta e a classe.
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Caixa de saida (Teste): 2 emails com erro a montar a mensagem (RuntimeException).');

        // Uma corrida sem erros nao avisa nada.
        Exceptions::fake();
        $this->assertSame(1, $this->deliverAll([$this->row('bia@exemplo.pt')]));
        Exceptions::assertNothingReported();
    }

    public function test_five_message_errors_in_a_row_stop_the_batch(): void
    {
        Exceptions::fake();
        $rows = [];
        // Quatro seguidos e um que sai: a conta recomeca.
        foreach (range(1, 4) as $n) {
            $rows[] = $this->row("falha{$n}@exemplo.pt");
        }
        $rows[] = $this->row('ana@exemplo.pt');
        // Cinco seguidos param a corrida: um template partido nao queima a fila.
        foreach (range(5, 10) as $n) {
            $rows[] = $this->row("falha{$n}@exemplo.pt");
        }

        $this->assertSame(10, $this->deliverAll($rows));

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $last = $rows[10]->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $last->status);
        $this->assertSame(0, $last->attempts);
        $this->assertSame(1, $rows[9]->refresh()->attempts);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Caixa de saida (Teste): 9 emails com erro a montar a mensagem (RuntimeException).');
    }

    public function test_a_session_refusal_gives_the_attempt_back(): void
    {
        $row = $this->row();
        $this->transport->script = [new UnexpectedResponseException('421 Service not available', 421)];

        $this->assertFalse($this->deliver($row));

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame(0, $row->attempts);
    }

    public function test_the_error_log_never_has_the_address(): void
    {
        Log::spy();
        Exceptions::fake();
        $row = $this->row('recusado@exemplo.pt');
        $this->transport->script = [$this->smtpRefusal(550, 'recusado@exemplo.pt')];

        $this->deliver($row, label: 'Automacoes');

        Exceptions::assertNothingReported();
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context = []): bool => $message === 'Automacoes: um email nao saiu.'
            && ($context['delivery_id'] ?? null) === $row->id
            && ($context['exception'] ?? null) === UnexpectedResponseException::class
            && ($context['code'] ?? null) === 550);
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
            Log::shouldNotHaveReceived($level, fn (...$arguments): bool => str_contains((string) json_encode($arguments), 'exemplo.pt')
                || str_contains((string) json_encode($arguments), 'Recipient'));
        }
    }

    public function test_a_queued_mailable_is_sent_now_not_queued(): void
    {
        Mail::fake();
        $row = $this->row();

        $this->assertTrue($this->deliver($row));

        Mail::assertSent(OutboxTestMail::class, fn (OutboxTestMail $mail): bool => $mail->hasTo('ana@exemplo.pt'));
        Mail::assertNothingQueued();
        $this->assertSame(OutboundEmail::STATUS_SENT, $row->refresh()->status);
    }

    public function test_the_template_version_is_recorded(): void
    {
        $order = Order::factory()->create([
            'email' => 'ana@exemplo.pt',
            'status' => 'shipped',
            'payment_status' => 'paid',
            'paid_at' => now(),
        ]);

        // Sem nada gravado, o email sai com o texto do catalogo: sem versao.
        $catalog = $this->row();
        $this->deliver($catalog, build: fn (): Mailable => new OrderShippedMail($order));
        $this->assertSame(OutboundEmail::STATUS_SENT, $catalog->refresh()->status);
        $this->assertNull($catalog->template_version);

        $templates = app(EmailTemplates::class);
        $templates->saveLayered('order_shipped', ['subject' => 'A caminho'], 0, null);
        $templates->saveLayered('order_shipped', ['subject' => 'Ja vai a caminho'], 1, null);

        $saved = $this->row('rui@exemplo.pt');
        $this->deliver($saved, build: fn (): Mailable => new OrderShippedMail($order));
        $this->assertSame(OutboundEmail::STATUS_SENT, $saved->refresh()->status);
        $this->assertSame(2, $saved->template_version);
        $this->assertSame('Ja vai a caminho', $this->transport->sent[1]->getSubject());

        // Um email sem template nao tem versao.
        $plain = $this->row('carla@exemplo.pt');
        $this->deliver($plain);
        $this->assertNull($plain->refresh()->template_version);
    }
}
