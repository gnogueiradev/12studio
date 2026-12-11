<?php

namespace Tests\Feature\Email;

use App\Email\Appearance\AppearancePreview;
use App\Mail\EmailAppearanceSampleMail;
use App\Models\Media;
use App\Models\User;
use App\Services\EmailAppearance;
use App\Services\SettingService;
use App\Services\StaleEmailAppearanceException;
use App\Services\ThemeSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\TestCase;

/**
 * O aspeto dos emails (App\Services\EmailAppearance) e o tema `studio`: com os
 * valores de origem o HTML e o de sempre; com outros, as cores, a letra e os
 * cantos chegam ao tema e as seccoes; nada que nao seja hex ou de uma lista
 * fechada chega ao CSS, e o rodape sai como texto.
 */
class EmailAppearanceTest extends TestCase
{
    use ComparesMailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixMailEnvironment();
    }

    private function appearance(): EmailAppearance
    {
        return app(EmailAppearance::class);
    }

    private function sampleHtml(): string
    {
        return (string) (new EmailAppearanceSampleMail)->render();
    }

    public function test_the_studio_theme_is_the_one_in_use(): void
    {
        $this->assertSame('studio', config('mail.markdown.theme'));
        $this->assertTrue(view()->exists('mail.studio'));
    }

    public function test_the_default_appearance_renders_the_same_html_as_the_laravel_default_theme(): void
    {
        $this->assertFalse($this->appearance()->isCustom());
        $studio = $this->sampleHtml();

        config(['mail.markdown.theme' => 'default']);
        $default = $this->sampleHtml();

        $this->assertSame($default, $studio);
        $this->assertStringContainsString('background-color: #fafafa', $studio);
        $this->assertStringContainsString('border-radius: 6px; background: #18181b;', $studio);
    }

    public function test_saving_the_defaults_keeps_the_fixtures_byte_for_byte(): void
    {
        $before = $this->sampleHtml();

        $this->appearance()->save(EmailAppearance::defaults(), 0, null);

        $this->assertSame(1, $this->appearance()->version());
        $this->assertFalse($this->appearance()->isCustom());
        $this->assertSame($before, $this->sampleHtml());
    }

    public function test_a_custom_appearance_reaches_the_theme_and_the_sections(): void
    {
        $clean = $this->appearance()->validate([
            'background' => '#F1ECE5',
            'card' => '#fffdf8',
            'text' => '#332f2b',
            'heading' => '#7c2d12',
            'link' => '#1d4ed8',
            'button' => '#c6a77b',
            'button_text' => '#18181b',
            'muted' => '#8a8178',
            'border' => '#d6cfc4',
            'font' => 'georgia',
            'radius' => 'round',
            'header' => 'name',
            'footer_text' => 'Rua das Flores, 12, Lisboa',
        ]);
        $this->appearance()->save($clean, 0, User::factory()->admin()->create());

        $html = $this->sampleHtml();

        // Hex em minusculas, sempre.
        $this->assertSame('#f1ece5', $this->appearance()->values()['background']);
        $this->assertStringContainsString('background-color: #f1ece5', $html);
        $this->assertStringContainsString('background-color: #fffdf8', $html);
        $this->assertStringContainsString("font-family: Georgia, 'Times New Roman', Times, serif", $html);
        $this->assertStringNotContainsString('BlinkMacSystemFont', $html);
        // O botao do Markdown e o das seccoes.
        $this->assertStringContainsString('border-radius: 24px', $html);
        $this->assertStringContainsString('border-radius: 12px; background: #c6a77b;', $html);
        $this->assertStringContainsString('color: #18181b; font-weight: 600', $html);
        // Os titulos das seccoes ganham a cor dos titulos.
        $this->assertMatchesRegularExpression('/<h2 style="[^"]*color: #7c2d12/', $html);
        $this->assertStringContainsString('border-top: 1px solid #d6cfc4', $html);
        $this->assertStringContainsString('color: #1d4ed8', $html);
        $this->assertStringContainsString('Rua das Flores, 12, Lisboa', $html);
        $this->assertStringContainsString('color: #8a8178', $html);

        foreach (array_values(EmailAppearance::DEFAULT_COLORS) as $old) {
            if ($old === '#18181b') {
                continue; // e o texto dos botoes escolhido acima
            }

            $this->assertStringNotContainsString($old, $html, "A cor de origem {$old} ficou no HTML.");
        }
    }

    public function test_the_header_shows_the_name_instead_of_the_logo_when_asked(): void
    {
        $media = Media::factory()->create(['path' => 'media/logo.png', 'mime' => 'image/png', 'width' => 200, 'height' => 100]);
        app(SettingService::class)->set(ThemeSettings::KEY, ['logo' => $media->id]);

        $this->assertStringContainsString('media/logo.png', $this->sampleHtml());

        $this->appearance()->save($this->appearance()->validate(['header' => 'name'], partial: true), 0, null);

        $html = $this->sampleHtml();
        $this->assertStringNotContainsString('media/logo.png', $html);
        $this->assertMatchesRegularExpression('/<a href="https:\/\/loja.test" style="[^"]*">\s*12studio\s*<\/a>/', $html);
    }

    public function test_a_dark_background_keeps_the_panel_and_the_header_name_readable(): void
    {
        $this->appearance()->save($this->appearance()->validate([
            'background' => '#3b2f2a',
            'card' => '#faf7f3',
            'text' => '#5a4d46',
            'heading' => '#3b2f2a',
            'border' => '#e4dad1',
            'header' => 'name',
        ], partial: true), 0, null);

        $tokens = $this->appearance()->themeTokens();
        $this->assertSame('#e4dad1', $tokens['panel_background']);
        $this->assertSame('#faf7f3', $tokens['header_name']);

        $html = $this->sampleHtml();
        $this->assertMatchesRegularExpression('/class="panel-content"[^>]*background-color: #e4dad1/', $html);
        $this->assertMatchesRegularExpression('/<a href="https:\/\/loja.test" style="[^"]*color: #faf7f3[^"]*">\s*12studio\s*<\/a>/', $html);
    }

    public function test_the_panel_falls_back_to_the_card_when_the_border_is_also_too_dark(): void
    {
        $this->appearance()->save($this->appearance()->validate([
            'background' => '#18181b',
            'border' => '#3f3f46',
            'card' => '#ffffff',
            'text' => '#52525b',
        ], partial: true), 0, null);

        $this->assertSame('#ffffff', $this->appearance()->themeTokens()['panel_background']);
    }

    public function test_the_footer_line_is_plain_escaped_text_without_markdown(): void
    {
        $clean = $this->appearance()->validate([
            'footer_text' => "  Rua & Filhos, Lda. — **NIF** 123\n\n[clica](javascript:alert(1)) # titulo  ",
        ], partial: true);

        $this->assertSame("Rua & Filhos, Lda. — **NIF** 123\n[clica](javascript:alert(1)) # titulo", $clean['footer_text']);
        $this->appearance()->save($clean, 0, null);

        $html = $this->sampleHtml();
        $this->assertStringContainsString('Rua &amp; Filhos, Lda. — **NIF** 123<br>[clica](javascript:alert(1)) # titulo</p>', $html);
        $this->assertStringNotContainsString('href="javascript', $html);
        $this->assertStringNotContainsString('<strong', substr($html, (int) strpos($html, 'Rua &amp;')));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function injections(): array
    {
        return [
            'cor com nome' => [['button' => 'red'], 'button'],
            'hex curto' => [['button' => '#fff'], 'button'],
            'hex com css a seguir' => [['button' => '#ffffff;background:url(https://x.test/a)'], 'button'],
            'hex com chaveta' => [['text' => '#000000}body{display:none'], 'text'],
            'hex com mudanca de linha' => [['card' => "#ffffff\n"], 'card'],
            'cor que nao e texto' => [['link' => ['#ffffff']], 'link'],
            'letra livre' => [['font' => 'Arial; color: red'], 'font'],
            'letra com aspas' => [['font' => "'Comic Sans MS'"], 'font'],
            'cantos em css' => [['radius' => '4px'], 'radius'],
            'topo desconhecido' => [['header' => '<img src=x>'], 'header'],
            'rodape com html' => [['footer_text' => '<script>alert(1)</script>'], 'footer_text'],
            'rodape com estilo' => [['footer_text' => 'a</p><style>*{color:red}</style>'], 'footer_text'],
            'rodape com controlo' => [['footer_text' => "linha\x00nula"], 'footer_text'],
            'rodape comprido' => [['footer_text' => str_repeat('a', 301)], 'footer_text'],
            'rodape com linhas a mais' => [['footer_text' => "1\n2\n3\n4"], 'footer_text'],
            'campo desconhecido' => [['css' => 'body{}'], 'appearance'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('injections')]
    public function test_validation_refuses_css_and_html_injection(array $input, string $field): void
    {
        try {
            $this->appearance()->validate($input, partial: true);
            $this->fail('Devia recusar.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public function test_validation_refuses_unreadable_contrast(): void
    {
        try {
            $this->appearance()->validate(['text' => '#fefefe', 'button_text' => '#18181b'], partial: true);
            $this->fail('Devia recusar.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('text', $e->errors());
            $this->assertArrayHasKey('button_text', $e->errors());
        }

        // A pre-visualizacao do backoffice deixa ver (gravar nao).
        $clean = $this->appearance()->validate(['text' => '#fefefe'], partial: true, checkContrast: false);
        $this->assertSame('#fefefe', $clean['text']);
    }

    public function test_a_full_validation_needs_every_field(): void
    {
        $this->expectException(ValidationException::class);

        $this->appearance()->validate(['button' => '#c6a77b']);
    }

    public function test_junk_written_straight_into_the_database_never_reaches_the_css(): void
    {
        app(SettingService::class)->set(EmailAppearance::KEY, [
            'version' => 3,
            'values' => [
                'button' => '#ffffff;}body{background:url(https://x.test)}',
                'font' => 'x;}</style><script>alert(1)</script>',
                'radius' => '99px',
                'header' => 'x',
                'footer_text' => '<img src=x onerror=alert(1)>',
                'heading' => '#7c2d12',
            ],
        ]);

        $values = $this->appearance()->values();
        $this->assertSame(EmailAppearance::DEFAULT_COLORS['button'], $values['button']);
        $this->assertSame(EmailAppearance::DEFAULT_FONT, $values['font']);
        $this->assertSame(EmailAppearance::DEFAULT_RADIUS, $values['radius']);
        $this->assertSame(EmailAppearance::DEFAULT_HEADER, $values['header']);
        $this->assertSame('', $values['footer_text']);
        $this->assertSame('#7c2d12', $values['heading']);

        $html = $this->sampleHtml();
        $this->assertStringNotContainsString('x.test', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onerror', $html);
    }

    public function test_saving_with_a_stale_version_changes_nothing(): void
    {
        $this->appearance()->save($this->appearance()->validate(['button' => '#7c2d12'], partial: true), 0, null);

        try {
            $this->appearance()->save($this->appearance()->validate(['button' => '#1d4ed8'], partial: true), 0, null);
            $this->fail('Devia recusar.');
        } catch (StaleEmailAppearanceException) {
        }

        $this->assertSame('#7c2d12', $this->appearance()->values()['button']);
        $this->assertSame(1, $this->appearance()->version());
    }

    public function test_trying_an_appearance_saves_nothing_and_always_restores(): void
    {
        $proposed = $this->appearance()->validate(['text' => '#3f3f46'], partial: true);

        $preview = app(AppearancePreview::class)->render($proposed, 'order_confirmation');
        $this->assertStringContainsString('#3f3f46', $preview['html']);
        $this->assertNotSame('', $preview['subject']);

        try {
            $this->appearance()->trying($proposed, fn () => throw new RuntimeException('a meio'));
        } catch (RuntimeException) {
        }

        $this->assertFalse($this->appearance()->isCustom());
        $this->assertSame(0, $this->appearance()->version());
        $this->assertStringNotContainsString('#3f3f46', $this->sampleHtml());
    }
}
