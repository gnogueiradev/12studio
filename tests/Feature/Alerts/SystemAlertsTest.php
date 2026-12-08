<?php

namespace Tests\Feature\Alerts;

use App\Alerts\AlertChannel;
use App\Alerts\SystemAlerts;
use App\Jobs\SendDiscordAlert;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use PDOException;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\TestCase;

class SystemAlertsTest extends TestCase
{
    use FakesDiscord;
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeDiscord();

        // O batimento e os backups precisam de um diretorio unico mesmo entre processos.
        $this->storage = sys_get_temp_dir().'/12studio-alerts-'.Str::uuid();
        File::ensureDirectoryExists($this->storage.'/framework');
        File::ensureDirectoryExists($this->storage.'/backups');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    private function boom(): RuntimeException
    {
        return new RuntimeException('A impressora pegou fogo');
    }

    public function test_the_same_error_warns_once_per_window_and_then_counts(): void
    {
        foreach (range(1, 5) as $ignored) {
            report($this->boom());
        }

        $this->assertSame(['💥 Erro — RuntimeException'], $this->alertTitles(AlertChannel::SYSTEM));

        $this->travel(11)->minutes();
        report($this->boom());

        $embed = $this->alertEmbed(AlertChannel::SYSTEM, 'Erro — RuntimeException');
        $this->assertCount(2, $this->alertTitles(AlertChannel::SYSTEM));
        $this->assertStringContainsString('A impressora pegou fogo', $this->embedText($embed));
    }

    public function test_the_repeat_count_arrives_with_the_next_warning(): void
    {
        foreach (range(1, 4) as $ignored) {
            report($this->boom());
        }

        $this->travel(11)->minutes();
        report($this->boom());

        $last = Http::recorded()->last()[0]->data()['embeds'][0];
        $this->assertStringContainsString('Repetições desde o último aviso: 3', $this->embedText($last));
    }

    public function test_the_request_label_hides_tokens(): void
    {
        $token = Str::random(64);

        // Os testes correm na consola, e la o rotulo e outro: aqui finge-se um
        // pedido web a meio de entrar com o link do email.
        (fn () => $this->isRunningInConsole = false)->call($this->app);
        $this->app->instance('request', Request::create('/entrar/'.$token.'?x=1'));

        report($this->boom());

        $text = $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Erro — RuntimeException'));
        $this->assertStringContainsString('GET /entrar/…', $text);
        $this->assertStringNotContainsString($token, $text);
        $this->assertStringNotContainsString('x=1', $text);
    }

    public function test_the_request_label_hides_a_token_with_trailing_punctuation(): void
    {
        $token = Str::random(32);

        // Um link `/e/` em texto, com o ponto final da frase colado.
        (fn () => $this->isRunningInConsole = false)->call($this->app);
        $this->app->instance('request', Request::create('/e/'.$token.').'));

        report($this->boom());

        $text = $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Erro — RuntimeException'));
        $this->assertStringContainsString('GET /e/…', $text);
        $this->assertStringNotContainsString($token, $text);
    }

    public function test_an_error_on_a_customer_request_never_names_the_customer(): void
    {
        // Como numa rota `auth:customer`: a guarda por omissao passa a ser a
        // do cliente, e a da equipa continua la ao lado.
        $admin = User::factory()->admin()->create(['name' => 'Dono da Loja']);
        $customer = User::factory()->create(['name' => 'Ana Cliente']);
        $this->actingAs($admin, 'web');
        $this->actingAs($customer, 'customer');

        report($this->boom());

        $text = $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Erro — RuntimeException'));
        $this->assertStringNotContainsString('Ana Cliente', $text);
        $this->assertStringNotContainsString("{$customer->id} · ", $text);
        $this->assertStringContainsString("Conta: {$admin->id} · Dono da Loja", $text);
    }

    public function test_a_failed_job_is_reported(): void
    {
        app(SystemAlerts::class)->jobFailed(new JobFailed('database', $this->job('App\\Mail\\OrderShippedMail'), new RuntimeException('SMTP recusou')));

        $text = $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Tarefa da fila falhou — OrderShippedMail'));
        $this->assertStringContainsString('SMTP recusou', $text);
    }

    public function test_a_database_error_reaches_discord_without_the_values_of_the_query(): void
    {
        report(new QueryException(
            'sqlite',
            'insert into "users" ("email", "name", "phone") values (?, ?, ?)',
            ['ana@example.com', 'Ana Silva', '912345678'],
            new PDOException('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: users.email'),
        ));

        $text = $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Erro — QueryException'));
        // O que serve para perceber o erro fica...
        $this->assertStringContainsString('UNIQUE constraint failed: users.email', $text);
        $this->assertStringContainsString('insert into "users" ("email", "name", "phone") values (?, ?, ?)', $text);
        // ...e os dados do cliente nao saem.
        $this->assertStringNotContainsString('ana@example.com', $text);
        $this->assertStringNotContainsString('Ana Silva', $text);
        $this->assertStringNotContainsString('912345678', $text);
    }

    public function test_a_database_error_wrapped_in_another_still_hides_the_values(): void
    {
        // Como o erro de uma view: a mensagem de fora copia a de dentro.
        $query = new QueryException('sqlite', 'select * from "users" where "name" = ?', ['Ana Silva'], new PDOException('no such column: nome'));
        report(new RuntimeException($query->getMessage().' (View: emails/order.blade.php)', 0, $query));

        $text = $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Erro — RuntimeException'));
        $this->assertStringContainsString('no such column: nome', $text);
        $this->assertStringNotContainsString('Ana Silva', $text);
    }

    public function test_the_output_of_a_failed_scheduled_task_loses_the_values_of_a_query(): void
    {
        $query = new QueryException('sqlite', 'update "users" set "name" = ? where "email" = ?', ['Ana Silva', 'ana@example.com'], new PDOException('database is locked'));
        $output = "In Connection.php line 838:\n\n  {$query->getMessage()}\n\nWrote to ana@example.com";

        app(SystemAlerts::class)->scheduledTaskFailed('orders:anonymize', $output);

        $text = $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Tarefa agendada falhou — orders:anonymize'));
        $this->assertStringContainsString('database is locked', $text);
        $this->assertStringNotContainsString('Ana Silva', $text);
        $this->assertStringNotContainsString('ana@example.com', $text);
    }

    public function test_an_email_inside_any_error_message_is_hidden(): void
    {
        report(new RuntimeException('Expected response code "250" but got "550" for recipient <ana.silva+loja@example.co.uk>.'));

        $text = $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Erro — RuntimeException'));
        $this->assertStringContainsString('<[email]>', $text);
        $this->assertStringNotContainsString('ana.silva', $text);
    }

    public function test_a_failed_job_hides_the_values_of_a_database_error_too(): void
    {
        $exception = new QueryException('sqlite', 'update "orders" set "email" = ? where "id" = ?', ['ana@example.com', 7], new PDOException('database is locked'));

        app(SystemAlerts::class)->jobFailed(new JobFailed('database', $this->job('App\\Mail\\OrderShippedMail'), $exception));

        $text = $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Tarefa da fila falhou — OrderShippedMail'));
        $this->assertStringContainsString('database is locked', $text);
        $this->assertStringNotContainsString('ana@example.com', $text);
    }

    /** Como um SMTP a serio: a mensagem traz o email do destinatario. */
    private function smtpRefusal(): UnexpectedResponseException
    {
        return new UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <ana@exemplo.pt>: User unknown".', 550);
    }

    public function test_a_mail_server_error_reaches_discord_without_its_message(): void
    {
        report($this->smtpRefusal());

        $text = $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Erro — UnexpectedResponseException'));
        $this->assertStringContainsString(UnexpectedResponseException::class, $text);
        $this->assertStringContainsString('550', $text);
        $this->assertStringNotContainsString('exemplo.pt', $text);
        $this->assertStringNotContainsString('User unknown', $text);
    }

    public function test_a_failed_mail_job_reaches_discord_without_the_server_message(): void
    {
        foreach ([$this->smtpRefusal(), new TransportException('Connection to smtp lost while sending to ana@exemplo.pt')] as $exception) {
            app(SystemAlerts::class)->jobFailed(new JobFailed('database', $this->job('App\\Mail\\NewsletterInviteMail'), $exception));
        }

        $texts = Http::recorded()
            ->map(fn (array $pair): string => $this->embedText((array) data_get($pair[0]->data(), 'embeds.0')))
            ->values();

        $this->assertCount(2, $texts);
        foreach ($texts as $text) {
            $this->assertStringContainsString('Tarefa da fila falhou — NewsletterInviteMail', $text);
            $this->assertStringNotContainsString('exemplo.pt', $text);
            $this->assertStringNotContainsString('User unknown', $text);
        }
        $this->assertStringContainsString(UnexpectedResponseException::class, $texts[0]);
        $this->assertStringContainsString('550', $texts[0]);
        $this->assertStringContainsString(TransportException::class, $texts[1]);
    }

    public function test_a_lost_discord_alert_does_not_alert_about_itself(): void
    {
        app(SystemAlerts::class)->jobFailed(new JobFailed('database', $this->job(SendDiscordAlert::class), new RuntimeException('Discord em baixo')));

        $this->assertSame([], $this->alertTitles(AlertChannel::SYSTEM));
    }

    public function test_a_backup_that_produced_a_file_reports_its_size(): void
    {
        file_put_contents($this->storage.'/backups/backup-20260925-040000.sqlite', str_repeat('x', 2048));

        app(SystemAlerts::class)->backupFinished();

        $this->assertStringContainsString('2 KB', $this->embedText($this->alertEmbed(AlertChannel::SYSTEM, 'Backup feito')));
    }

    public function test_a_backup_that_produced_nothing_is_a_failure(): void
    {
        app(SystemAlerts::class)->backupFinished();

        $this->assertAlerted(AlertChannel::SYSTEM, 'Backup falhou');
    }

    public function test_a_stopped_scheduler_is_noticed_by_the_health_check(): void
    {
        touch($this->storage.'/framework/scheduler-heartbeat', now()->subMinutes(15)->getTimestamp());

        $this->get('/up')->assertOk();
        $this->get('/up')->assertOk();

        $this->assertSame(['⏱️ Scheduler parado há 15 min'], $this->alertTitles(AlertChannel::SYSTEM));

        // Voltou: o proximo batimento avisa.
        app(SystemAlerts::class)->heartbeat();

        $this->assertAlerted(AlertChannel::SYSTEM, 'Scheduler voltou a bater');
    }

    public function test_a_beating_scheduler_is_quiet(): void
    {
        app(SystemAlerts::class)->heartbeat();

        $this->get('/up')->assertOk();

        $this->assertSame([], $this->alertTitles(AlertChannel::SYSTEM));
    }

    public function test_the_alert_jobs_are_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events());

        $expression = fn (string $needle): ?string => $events
            ->first(fn ($event): bool => str_contains((string) ($event->command ?? $event->description), $needle))
            ?->expression;

        $this->assertSame('0 * * * *', $expression('alerts:check'));
        $this->assertSame('*/15 * * * *', $expression('alerts:mcp-reads'));
        $this->assertSame('* * * * *', $expression('alerts:heartbeat'));
    }

    private function job(string $name): Job
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn($name);
        $job->shouldReceive('getQueue')->andReturn('default');
        $job->shouldReceive('attempts')->andReturn(3);

        return $job;
    }
}
