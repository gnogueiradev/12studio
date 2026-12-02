<?php

namespace Tests\Feature\Newsletter;

use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\PromoCode;
use App\Models\User;
use App\Newsletter\NewsletterRenderer;
use App\Newsletter\NewsletterSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Os blocos cupao e divisor. O cupao so leva um codigo publico que sirva hoje,
 * e volta a ser conferido quando a newsletter comeca a sair.
 */
class NewsletterBlocksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
    }

    /**
     * @param  array<int, array<string, mixed>>  $sections
     * @return array<string, mixed>
     */
    private function form(array $sections): array
    {
        return [
            'subject' => 'Novidades de dezembro',
            'preheader' => 'Há um código',
            'sections' => $sections,
        ];
    }

    public function test_a_coupon_needs_a_valid_public_code(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $refused = [
            'pessoal' => PromoCode::factory()->create(['email' => 'ana@exemplo.pt'])->code,
            'automatico' => PromoCode::factory()->create(['channel' => PromoCode::CHANNEL_WELCOME])->code,
            'expirado' => PromoCode::factory()->create(['expires_at' => now()->subMinute()])->code,
            'inativo' => PromoCode::factory()->create(['is_active' => false])->code,
            'por começar' => PromoCode::factory()->create(['starts_at' => now()->addDay()])->code,
            'esgotado' => PromoCode::factory()->create(['max_uses' => 2, 'uses_count' => 2])->code,
            'inexistente' => 'NAOEXISTE',
            'vazio' => '',
        ];

        foreach ($refused as $case => $code) {
            $this->post(route('admin.newsletter.store'), $this->form([
                ['type' => 'heading', 'text' => 'Olá'],
                ['type' => 'coupon', 'code' => $code, 'text' => 'Para ti'],
            ]))->assertSessionHasErrors('sections.1.code', "O código {$case} passou.");
        }

        $this->assertDatabaseCount('newsletters', 0);

        PromoCode::factory()->create(['code' => 'NATAL10', 'expires_at' => now()->addWeek(), 'max_uses' => 5, 'uses_count' => 4]);

        $this->post(route('admin.newsletter.store'), $this->form([
            ['type' => 'coupon', 'code' => 'NATAL10', 'text' => str_repeat('a', 201)],
        ]))->assertSessionHasErrors('sections.0.text');

        $this->post(route('admin.newsletter.store'), $this->form([
            ['type' => 'coupon', 'code' => ' natal10 ', 'text' => '<b>10%</b> no Natal'],
            ['type' => 'divider', 'extra' => 'fora'],
        ]))->assertSessionHasNoErrors();

        $this->assertSame([
            ['type' => 'coupon', 'code' => 'NATAL10', 'text' => '10% no Natal'],
            ['type' => 'divider'],
        ], Newsletter::query()->sole()->sections);
    }

    public function test_coupon_and_divider_render_in_html_and_text(): void
    {
        PromoCode::factory()->create(['code' => 'NATAL10', 'expires_at' => '2026-12-31 23:59:00']);
        PromoCode::factory()->create(['code' => 'SEMPRE5']);

        $newsletter = Newsletter::factory()->create(['sections' => [
            ['type' => 'heading', 'text' => 'Olá'],
            ['type' => 'coupon', 'code' => 'NATAL10', 'text' => 'Dez por cento & portes'],
            ['type' => 'divider'],
            ['type' => 'coupon', 'code' => 'SEMPRE5', 'text' => ''],
        ]]);

        $rendered = app(NewsletterRenderer::class)->render($newsletter);

        $this->assertStringContainsString('NATAL10', $rendered['html']);
        $this->assertStringContainsString('Válido até 31/12/2026', $rendered['html']);
        $this->assertStringContainsString('Dez por cento &amp; portes', $rendered['html']);
        $this->assertStringContainsString('SEMPRE5', $rendered['html']);
        $this->assertStringContainsString('Sem validade', $rendered['html']);
        $this->assertMatchesRegularExpression('/<hr style="[^"]+">/', $rendered['html']);

        $this->assertStringContainsString("Dez por cento & portes\nCódigo: NATAL10 (válido até 31/12/2026)", $rendered['text']);
        $this->assertStringContainsString("\n\n---\n\n", $rendered['text']);
        $this->assertStringContainsString('Código: SEMPRE5 (sem validade)', $rendered['text']);
    }

    public function test_the_coupon_text_keeps_its_lines(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        PromoCode::factory()->create(['code' => 'NATAL10', 'expires_at' => '2026-12-31 23:59:00']);

        $this->post(route('admin.newsletter.store'), $this->form([
            ['type' => 'coupon', 'code' => 'NATAL10', 'text' => "Linha 1\r\n\r\nLinha 3"],
            ['type' => 'heading', 'text' => 'Depois do cupão'],
        ]))->assertSessionHasNoErrors();

        $newsletter = Newsletter::query()->sole();
        $this->assertSame("Linha 1\n\nLinha 3", $newsletter->sections[0]['text']);

        $rendered = app(NewsletterRenderer::class)->render($newsletter);

        // Sem linhas em branco dentro da tabela: o CommonMark nao a parte, e
        // o que vem a seguir continua a ser HTML.
        $this->assertStringContainsString('Linha 1<br><br>Linha 3</p>', $rendered['html']);
        $this->assertMatchesRegularExpression('/NATAL10<\/p>/', $rendered['html']);
        $this->assertMatchesRegularExpression('/>Depois do cupão<\/h2>/', $rendered['html']);
        $this->assertStringNotContainsString('&lt;', $rendered['html']);
        $this->assertStringContainsString("Linha 1\n\nLinha 3\nCódigo: NATAL10", $rendered['text']);
    }

    public function test_a_coupon_invalid_at_start_renders_empty(): void
    {
        Mail::fake();
        // Alguem a quem enviar: sem ninguem, o "Enviar" recusa.
        NewsletterSubscription::factory()->create();
        $this->actingAs(User::factory()->admin()->create());
        $promoCode = PromoCode::factory()->create(['code' => 'NATAL10']);

        $this->post(route('admin.newsletter.store'), $this->form([
            ['type' => 'heading', 'text' => 'Olá a todos'],
            ['type' => 'coupon', 'code' => 'NATAL10', 'text' => 'Para ti'],
        ]))->assertSessionHasNoErrors();

        $newsletter = Newsletter::query()->sole();

        // Desativado entre a gravacao e o "Enviar".
        $promoCode->update(['is_active' => false]);

        app(NewsletterSender::class)->start($newsletter);
        $newsletter->refresh();

        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->status);
        $this->assertStringContainsString('Olá a todos', (string) $newsletter->html);
        $this->assertStringNotContainsString('NATAL10', (string) $newsletter->html);
        $this->assertStringNotContainsString('Para ti', (string) $newsletter->html);
        $this->assertStringNotContainsString('NATAL10', (string) $newsletter->text);
        $this->assertStringNotContainsString('Código:', (string) $newsletter->text);
    }
}
