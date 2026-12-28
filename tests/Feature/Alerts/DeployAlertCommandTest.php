<?php

namespace Tests\Feature\Alerts;

use App\Alerts\AlertChannel;
use App\Alerts\AlertWebhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * O Jenkins pede a app que avise do deploy, e so usa a credencial dele se o
 * comando falhar: o codigo de saida tem de dizer a verdade.
 */
class DeployAlertCommandTest extends TestCase
{
    use FakesDiscord;
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = (string) tempnam(sys_get_temp_dir(), 'deploy');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    public function test_the_first_line_is_the_title_and_the_rest_the_description(): void
    {
        $this->fakeDiscord();
        file_put_contents($this->file, "❌ Deploy falhou\nabc1234 — fix: \"aspas\" e \$HOME\nVer a consola: https://jenkins.test/1/");

        $this->artisan('alerts:deploy', ['file' => $this->file, '--level' => 'danger'])->assertSuccessful();

        $embed = $this->alertEmbed(AlertChannel::SYSTEM, 'Deploy falhou');
        $this->assertSame('❌ Deploy falhou', $embed['title']);
        $this->assertSame("abc1234 — fix: \"aspas\" e \$HOME\nVer a consola: https://jenkins.test/1/", $embed['description']);
        $this->assertSame(0xEF4444, $embed['color']);
    }

    public function test_it_uses_the_webhook_saved_in_the_backoffice(): void
    {
        Http::fake(['discord.com/*' => Http::response('', 204)]);
        $url = 'https://discord.com/api/webhooks/1/token';
        app(AlertWebhooks::class)->set(AlertChannel::SYSTEM, $url);
        file_put_contents($this->file, '✅ Deploy OK');

        $this->artisan('alerts:deploy', ['file' => $this->file, '--level' => 'success'])->assertSuccessful();

        Http::assertSent(fn ($request): bool => $request->url() === $url);
    }

    public function test_it_does_not_wait_for_the_queue(): void
    {
        // O worker esta parado a meio do deploy: pela fila, o aviso esperava.
        Queue::fake();
        $this->fakeDiscord();
        file_put_contents($this->file, '🚀 Deploy começou');

        $this->artisan('alerts:deploy', ['file' => $this->file])->assertSuccessful();

        $this->assertAlerted(AlertChannel::SYSTEM, 'Deploy começou');
        Queue::assertNothingPushed();
    }

    public function test_it_fails_without_a_webhook_so_jenkins_uses_its_own(): void
    {
        Http::fake();
        config(['alerts.webhooks.sistema' => null]);
        file_put_contents($this->file, '✅ Deploy OK');

        $this->artisan('alerts:deploy', ['file' => $this->file])->assertFailed();

        Http::assertNothingSent();
    }

    public function test_it_fails_when_discord_refuses(): void
    {
        $this->fakeDiscord(Http::response('', 404));
        file_put_contents($this->file, '✅ Deploy OK');

        $this->artisan('alerts:deploy', ['file' => $this->file])->assertFailed();
    }

    public function test_it_fails_without_a_message(): void
    {
        $this->fakeDiscord();
        file_put_contents($this->file, "\n");

        $this->artisan('alerts:deploy', ['file' => $this->file])->assertFailed();

        Http::assertNothingSent();
    }
}
