<?php

namespace Tests\Feature\Mcp;

use App\Email\Appearance\AppearanceProposals;
use App\Http\Controllers\Admin\Marketing\EmailAppearanceController;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\EmailAppearanceGetTool;
use App\Mcp\Tools\Write\EmailAppearanceSaveTool;
use App\Models\User;
use App\Services\EmailAppearance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * O aspeto dos emails pelo MCP: `email_appearance_get` e o
 * `email_appearance_save` em dois passos, com a versao e o `preview_url`.
 */
class EmailAppearanceToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function writer(?User $as = null): PendingTestResponse
    {
        $as ??= $this->admin;
        Passport::actingAs($as, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($as);
    }

    private function reader(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read']);

        return StudioServer::actingAs($this->admin);
    }

    /** Depois do MCP (o guard do Passport), as paginas do backoffice voltam a sessao. */
    private function useTheWebGuard(): void
    {
        auth()->forgetGuards();
        auth()->shouldUse('web');
    }

    private function appearance(): EmailAppearance
    {
        return app(EmailAppearance::class);
    }

    /**
     * O primeiro passo: devolve a confirmacao e o `preview_url`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: string, 1: string}
     */
    private function ask(array $arguments, ?User $as = null): array
    {
        $token = null;
        $url = null;

        $this->writer($as)->tool(EmailAppearanceSaveTool::class, $arguments)
            ->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$token, &$url): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                $url = $json->toArray()['preview_url'] ?? null;
                $json->has('changes')->has('appearance')->has('expira_em')->etc();
            });

        $this->assertIsString($token);
        $this->assertIsString($url);

        return [$token, $url];
    }

    public function test_get_shows_values_defaults_options_and_version(): void
    {
        $this->reader()->tool(EmailAppearanceGetTool::class)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('version', 0)
                ->where('custom', false)
                ->where('values', EmailAppearance::defaults())
                ->where('defaults', EmailAppearance::defaults())
                ->has('options.fonts', count(EmailAppearance::FONTS))
                ->has('options.radii', count(EmailAppearance::RADII))
                ->has('options.colors', count(EmailAppearance::DEFAULT_COLORS))
                ->where('changed_at', null)
                ->etc());
    }

    public function test_save_asks_first_and_only_saves_with_the_confirmation(): void
    {
        $arguments = ['fields' => ['button' => '#1D4ED8', 'radius' => 'medium'], 'version' => 0];
        [$token, $url] = $this->ask($arguments);

        // O primeiro passo nao grava nada.
        $this->assertSame(0, $this->appearance()->version());
        $this->assertFalse($this->appearance()->isCustom());
        $this->assertSame(route('admin.marketing.templates.appearance.proposal', $token), $url);

        $this->writer()->tool(EmailAppearanceSaveTool::class, [...$arguments, 'confirmacao' => $token])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('version', 1)
                ->where('changes.button', ['before' => '#18181b', 'after' => '#1d4ed8'])
                ->where('changes.radius', ['before' => 'small', 'after' => 'medium'])
                ->etc());

        $values = $this->appearance()->values();
        $this->assertSame('#1d4ed8', $values['button']);
        $this->assertSame('medium', $values['radius']);
        // O resto fica como estava.
        $this->assertSame(EmailAppearance::DEFAULT_COLORS['text'], $values['text']);
        $this->assertSame(1, $this->appearance()->version());

        // A confirmacao e de uso unico, e a proposta vai com ela.
        $this->assertNull(AppearanceProposals::get($token));
        $this->writer()->tool(EmailAppearanceSaveTool::class, [...$arguments, 'version' => 1, 'confirmacao' => $token])
            ->assertHasErrors([EmailAppearanceSaveTool::EXPIRED_MESSAGE]);
    }

    public function test_the_confirmation_only_covers_the_exact_request(): void
    {
        [$token] = $this->ask(['fields' => ['button' => '#1d4ed8'], 'version' => 0]);

        $this->writer()->tool(EmailAppearanceSaveTool::class, ['fields' => ['button' => '#7c2d12'], 'version' => 0, 'confirmacao' => $token])
            ->assertHasErrors([EmailAppearanceSaveTool::EXPIRED_MESSAGE]);

        // Outra conta com uma confirmacao valida.
        [$token] = $this->ask(['fields' => ['button' => '#1d4ed8'], 'version' => 0]);
        $other = User::factory()->admin()->create();
        $this->writer($other)->tool(EmailAppearanceSaveTool::class, ['fields' => ['button' => '#1d4ed8'], 'version' => 0, 'confirmacao' => $token])
            ->assertHasErrors([EmailAppearanceSaveTool::EXPIRED_MESSAGE]);

        $this->assertSame(0, $this->appearance()->version());
    }

    public function test_a_stale_version_is_refused(): void
    {
        $arguments = ['fields' => ['button' => '#1d4ed8'], 'version' => 0];
        [$token] = $this->ask($arguments);

        // Entretanto, o backoffice grava.
        $this->appearance()->save($this->appearance()->validate(['heading' => '#7c2d12'], partial: true), 0, $this->admin);

        $this->writer()->tool(EmailAppearanceSaveTool::class, [...$arguments, 'confirmacao' => $token])
            ->assertHasErrors([EmailAppearance::STALE_MESSAGE]);
        $this->writer()->tool(EmailAppearanceSaveTool::class, [...$arguments, 'version' => 1, 'confirmacao' => $token])
            ->assertHasErrors([EmailAppearanceSaveTool::EXPIRED_MESSAGE]);

        $this->assertSame(EmailAppearance::DEFAULT_COLORS['button'], $this->appearance()->values()['button']);
        $this->assertSame('#7c2d12', $this->appearance()->values()['heading']);
    }

    public function test_injected_css_or_html_is_refused_without_a_confirmation(): void
    {
        $attempts = [
            ['button' => '#ffffff;background:url(https://x.test)'],
            ['font' => 'Arial;}</style><script>alert(1)</script>'],
            ['radius' => '0;display:none'],
            ['footer_text' => '<a href="https://x.test">ganha</a>'],
            ['css' => 'body{display:none}'],
            ['text' => '#fefefe'],
        ];

        foreach ($attempts as $fields) {
            $this->writer()->tool(EmailAppearanceSaveTool::class, ['fields' => $fields, 'version' => 0])
                ->assertHasErrors()
                ->assertDontSee('confirmacao');
        }

        $this->writer()->tool(EmailAppearanceSaveTool::class, ['fields' => [], 'version' => 0])->assertHasErrors();
        $this->assertSame(0, $this->appearance()->version());
    }

    public function test_a_read_only_key_cannot_save(): void
    {
        $this->reader()->tool(EmailAppearanceSaveTool::class, ['fields' => ['button' => '#1d4ed8'], 'version' => 0])
            ->assertNotRegistered();
    }

    public function test_the_preview_url_shows_the_proposal_to_admins_only_while_it_is_valid(): void
    {
        $arguments = ['fields' => ['button' => '#1d4ed8', 'footer_text' => 'Rua & Filhos'], 'version' => 0];
        [$token, $url] = $this->ask($arguments);
        $this->useTheWebGuard();

        $this->get($url)->assertRedirect('/login');
        $this->actingAs(User::factory()->production()->create())->get($url)->assertForbidden();

        $response = $this->actingAs($this->admin)->get($url)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Proposta por gravar — Aspeto dos emails')
            ->assertSee('<iframe class="proposal-frame" title="Email proposto" sandbox="" srcdoc="', false);

        $email = html_entity_decode((string) preg_replace('/.*srcdoc="([^"]*)".*/s', '$1', (string) $response->getContent()), ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString('#1d4ed8', $email);
        $this->assertStringContainsString('Rua &amp; Filhos', $email);

        // Ver nao grava nada; depois de confirmar, o link morre.
        $this->assertSame(0, $this->appearance()->version());
        $this->writer()->tool(EmailAppearanceSaveTool::class, [...$arguments, 'confirmacao' => $token])->assertOk();
        $this->useTheWebGuard();

        $this->actingAs($this->admin)->get($url)
            ->assertNotFound()
            ->assertSee(EmailAppearanceController::PROPOSAL_GONE)
            ->assertDontSee('<iframe', false);
    }
}
