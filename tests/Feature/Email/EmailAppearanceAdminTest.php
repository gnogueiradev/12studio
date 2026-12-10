<?php

namespace Tests\Feature\Email;

use App\Models\User;
use App\Services\EmailAppearance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Templates → Aspeto dos emails no backoffice: so admins, gravar com a versao
 * lida, e a pre-visualizacao com o aspeto por gravar.
 */
class EmailAppearanceAdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create(['name' => 'Rita Admin']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = [], int $version = 0): array
    {
        return [...EmailAppearance::defaults(), 'version' => $version, ...$overrides];
    }

    public function test_only_admins_get_in(): void
    {
        $requests = [
            ['get', route('admin.marketing.templates.appearance.edit'), []],
            ['put', route('admin.marketing.templates.appearance.update'), $this->form(['button' => '#1d4ed8'])],
            ['post', route('admin.marketing.templates.appearance.preview'), $this->form()],
            ['get', route('admin.marketing.templates.appearance.proposal', 'qualquercoisa'), []],
        ];

        foreach ($requests as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertRedirect('/login');
        }

        $production = User::factory()->production()->create();
        foreach ($requests as [$method, $url, $data]) {
            $this->actingAs($production)->{$method}($url, $data)->assertForbidden();
        }

        $customer = User::factory()->create();
        foreach ($requests as [$method, $url, $data]) {
            $this->actingAs($customer)->{$method}($url, $data)->assertRedirect('/login');
        }

        $this->assertSame(0, app(EmailAppearance::class)->version());
    }

    public function test_the_page_shows_the_current_appearance_and_the_options(): void
    {
        $this->actingAs($this->admin())
            ->get(route('admin.marketing.templates.appearance.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/templates/aspeto')
                ->where('appearance', EmailAppearance::defaults())
                ->where('defaults', EmailAppearance::defaults())
                ->where('version', 0)
                ->where('custom', false)
                ->has('options.fonts', count(EmailAppearance::FONTS))
                ->has('options.colors', count(EmailAppearance::DEFAULT_COLORS))
                ->where('emails.0.value', 'amostra')
                ->etc());
    }

    public function test_an_admin_saves_with_the_version_read(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put(route('admin.marketing.templates.appearance.update'), $this->form(['button' => '#1D4ED8', 'font' => 'georgia', 'footer_text' => 'Rua das Flores, 12']))
            ->assertRedirect(route('admin.marketing.templates.appearance.edit'))
            ->assertSessionHasNoErrors();

        $appearance = app(EmailAppearance::class);
        $this->assertSame('#1d4ed8', $appearance->values()['button']);
        $this->assertSame('georgia', $appearance->values()['font']);
        $this->assertSame(1, $appearance->version());

        $this->actingAs($admin)
            ->get(route('admin.marketing.templates.appearance.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('version', 1)
                ->where('custom', true)
                ->where('changedBy', 'Rita Admin')
                ->where('appearance.footer_text', 'Rua das Flores, 12')
                ->etc());

        // Outra aba com a versao antiga: erro e nada muda.
        $this->actingAs($admin)
            ->put(route('admin.marketing.templates.appearance.update'), $this->form(['button' => '#7c2d12']))
            ->assertSessionHasErrors(['version' => EmailAppearance::STALE_MESSAGE]);
        $this->assertSame('#1d4ed8', app(EmailAppearance::class)->values()['button']);
    }

    public function test_saving_refuses_injection_unreadable_colors_and_missing_fields(): void
    {
        $admin = $this->admin();
        $url = route('admin.marketing.templates.appearance.update');

        $this->actingAs($admin)->put($url, $this->form(['button' => '#ffffff;background:url(https://x.test)']))->assertSessionHasErrors('button');
        $this->actingAs($admin)->put($url, $this->form(['font' => 'Arial;}</style>']))->assertSessionHasErrors('font');
        $this->actingAs($admin)->put($url, $this->form(['radius' => '3px']))->assertSessionHasErrors('radius');
        $this->actingAs($admin)->put($url, $this->form(['footer_text' => '<b>ola</b>']))->assertSessionHasErrors('footer_text');
        $this->actingAs($admin)->put($url, $this->form(['text' => '#fdfdfd']))->assertSessionHasErrors('text');
        $this->actingAs($admin)->put($url, ['version' => 0, 'button' => '#1d4ed8'])->assertSessionHasErrors(['background', 'font']);
        $this->actingAs($admin)->put($url, $this->form(['version' => null]))->assertSessionHasErrors('version');

        $this->assertSame(0, app(EmailAppearance::class)->version());
    }

    public function test_the_preview_renders_the_unsaved_appearance(): void
    {
        $admin = $this->admin();
        $url = route('admin.marketing.templates.appearance.preview');

        $this->actingAs($admin)
            ->postJson($url, $this->form(['button' => '#1d4ed8', 'email' => 'amostra']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('subject', fn (string $subject): bool => str_starts_with($subject, 'Exemplo do aspeto dos emails'))
            ->assertJson(fn ($json) => $json->where('html', fn (string $html): bool => str_contains($html, '#1d4ed8'))->etc());

        // Um template do catalogo, com os dados de exemplo; o contraste nao
        // impede de ver.
        $this->actingAs($admin)
            ->postJson($url, $this->form(['text' => '#fdfdfd', 'email' => 'order_confirmation']))
            ->assertOk()
            ->assertJson(fn ($json) => $json->where('html', fn (string $html): bool => str_contains($html, 'color: #fdfdfd'))->etc());

        $this->actingAs($admin)->postJson($url, $this->form(['email' => 'nao_existe']))->assertStatus(422);
        $this->actingAs($admin)->postJson($url, $this->form(['button' => 'red}']))->assertStatus(422)->assertJsonValidationErrors('button');

        // Ver nao grava nada.
        $this->assertSame(0, app(EmailAppearance::class)->version());
        $this->assertFalse(app(EmailAppearance::class)->isCustom());
    }
}
