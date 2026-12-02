<?php

namespace Tests\Feature\Newsletter;

use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Email\OutboxDelivery;
use App\Email\Templates\EmailTemplates;
use App\Email\Tracking\ClickTracking;
use App\Mail\NewsletterMail;
use App\Models\EmailLink;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Newsletter\NewsletterRenderer;
use App\Newsletter\NewsletterSections;
use App\Newsletter\Subscriptions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * O bloco `columns`: 2 ou 3 colunas lado a lado (empilham no telemovel), cada
 * uma com imagem, titulo, texto e botao.
 */
class NewsletterColumnsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
        config(['app.url' => 'https://loja.test']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function column(array $overrides = []): array
    {
        return [
            'title' => 'Vasos',
            'text' => 'Feitos **à mão**.',
            ...$overrides,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @return array<string, mixed>
     */
    private function block(array $columns): array
    {
        return ['type' => 'columns', 'columns' => $columns];
    }

    /**
     * @param  array<mixed>  $sections
     * @return array<string, string>
     */
    private function errorsOf(array $sections, string $type = CampaignType::NEWSLETTER): array
    {
        try {
            NewsletterSections::clean($sections, $type);
        } catch (ValidationException $e) {
            return array_map(fn (array $messages): string => $messages[0], $e->errors());
        }

        $this->fail('Devia ter recusado.');
    }

    public function test_clean_accepts_two_and_three_columns_and_refuses_one_and_four(): void
    {
        $two = [$this->column(), $this->column(['title' => 'Copos'])];
        $three = [...$two, $this->column(['title' => 'Pratos'])];

        $this->assertCount(2, NewsletterSections::clean([$this->block($two)])[0]['columns']);
        $this->assertCount(3, NewsletterSections::clean([$this->block($three)])[0]['columns']);

        $this->assertArrayHasKey('sections.0.columns', $this->errorsOf([$this->block([$this->column()])]));
        $this->assertArrayHasKey('sections.0.columns', $this->errorsOf([$this->block([...$three, $this->column()])]));
        $this->assertArrayHasKey('sections.0.columns', $this->errorsOf([['type' => 'columns']]));
    }

    public function test_clean_keeps_only_the_known_fields_of_a_column(): void
    {
        $media = Media::factory()->create();

        $clean = NewsletterSections::clean([$this->block([
            [
                'media_id' => (string) $media->id,
                'alt' => ' Um vaso ',
                'title' => '<b>Vasos</b>',
                'text' => 'Feitos **à mão**.',
                'button_label' => 'Ver',
                'button_url' => '/produtos',
                'extra' => 'fora',
            ],
            ['title' => 'Só título'],
        ])]);

        $this->assertSame([
            'type' => 'columns',
            'columns' => [
                [
                    'media_id' => $media->id,
                    'alt' => 'Um vaso',
                    'title' => 'Vasos',
                    'text' => 'Feitos **à mão**.',
                    'button_label' => 'Ver',
                    'button_url' => '/produtos',
                ],
                [
                    'media_id' => null,
                    'alt' => '',
                    'title' => 'Só título',
                    'text' => '',
                    'button_label' => '',
                    'button_url' => '',
                ],
            ],
        ], $clean[0]);
    }

    public function test_errors_name_the_path_of_the_column_and_the_field(): void
    {
        $errors = $this->errorsOf([
            ['type' => 'divider'],
            ['type' => 'divider'],
            $this->block([
                $this->column(),
                $this->column(['button_label' => 'Ver', 'button_url' => 'http://exemplo.pt/x']),
                $this->column(['button_label' => 'Ver']),
            ]),
        ]);

        $this->assertArrayHasKey('sections.2.columns.1.button_url', $errors);
        $this->assertStringStartsWith('Coluna 2:', $errors['sections.2.columns.1.button_url']);
        $this->assertStringStartsWith('Coluna 3:', $errors['sections.2.columns.2.button_url']);
        $this->assertArrayHasKey('sections.2.columns.2.button_url', $errors);
        $this->assertArrayNotHasKey('sections.2.columns.0.button_url', $errors);
    }

    public function test_an_empty_column_a_button_without_a_label_and_long_fields_are_refused(): void
    {
        $errors = $this->errorsOf([$this->block([
            ['alt' => 'só alt', 'button_label' => '', 'button_url' => ''],
            $this->column(['button_url' => '/produtos']),
            $this->column(['title' => str_repeat('a', 81), 'text' => str_repeat('b', 401), 'button_label' => str_repeat('c', 41), 'button_url' => '/x', 'alt' => str_repeat('d', 151), 'media_id' => 999999]),
        ])]);

        $this->assertArrayHasKey('sections.0.columns.0', $errors);
        $this->assertArrayHasKey('sections.0.columns.1.button_label', $errors);
        $this->assertArrayHasKey('sections.0.columns.2.title', $errors);
        $this->assertArrayHasKey('sections.0.columns.2.text', $errors);
        $this->assertArrayHasKey('sections.0.columns.2.button_label', $errors);
        $this->assertArrayHasKey('sections.0.columns.2.alt', $errors);
        $this->assertArrayHasKey('sections.0.columns.2.media_id', $errors);
    }

    public function test_a_disallowed_url_is_refused(): void
    {
        foreach (['javascript:alert(1)', '//evil.test/x', 'http://exemplo.pt', '/\\evil'] as $url) {
            $errors = $this->errorsOf([$this->block([
                $this->column(),
                $this->column(['button_label' => 'Ver', 'button_url' => $url]),
            ])]);

            $this->assertArrayHasKey('sections.0.columns.1.button_url', $errors, $url);
        }
    }

    public function test_columns_are_allowed_wherever_images_are(): void
    {
        foreach (CampaignType::ALL as $type) {
            $this->assertSame(
                in_array('image', CampaignType::blocks($type), true),
                in_array('columns', CampaignType::blocks($type), true),
                $type,
            );
        }

        $this->assertNotSame([], NewsletterSections::clean([$this->block([$this->column(), $this->column()])], CampaignType::SERVICE));
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @return array{html: string, text: string}
     */
    private function render(array $columns): array
    {
        $newsletter = Newsletter::factory()->create(['sections' => [$this->block($columns)]]);

        return app(NewsletterRenderer::class)->render($newsletter);
    }

    public function test_html_puts_the_columns_side_by_side_and_stacks_them_on_phones(): void
    {
        $media = Media::factory()->create(['path' => 'media/vaso.jpg']);

        $html = $this->render([
            $this->column(['media_id' => $media->id, 'alt' => 'Um vaso', 'button_label' => 'Ver vasos', 'button_url' => '/produtos']),
            $this->column(['title' => 'Copos & taças']),
            $this->column(['title' => 'Pratos']),
        ])['html'];

        // Uma linha de tabela com tres celulas iguais.
        $this->assertStringContainsString('width="152"', $html);
        $this->assertStringContainsString('cellpadding="0" cellspacing="0" border="0"', $html);
        $this->assertSame(3, substr_count($html, 'class="newsletter-column"'));
        $this->assertSame(3, substr_count($html, 'width="33%"'));
        $this->assertMatchesRegularExpression('~<strong[^>]*>à mão</strong>~u', $html);
        $this->assertStringContainsString('Copos &amp; taças', $html);
        $this->assertStringContainsString('src="https://loja.test/storage/media/vaso.jpg"', $html);
        $this->assertStringContainsString('alt="Um vaso"', $html);
        $this->assertStringContainsString('href="https://loja.test/produtos"', $html);
        $this->assertStringContainsString('Ver vasos', $html);
        // O CSS que empilha, no cabecalho.
        $this->assertMatchesRegularExpression('/@media[^{]*max-width[^{]*\{[^}]*\.newsletter-column[^}]*display:\s*block\s*!important/s', $html);

        $two = $this->render([$this->column(), $this->column()])['html'];
        $this->assertSame(2, substr_count($two, 'width="50%"'));
    }

    public function test_a_newsletter_without_columns_does_not_get_the_stacking_css(): void
    {
        $newsletter = Newsletter::factory()->create();

        $html = app(NewsletterRenderer::class)->render($newsletter)['html'];

        $this->assertStringNotContainsString('newsletter-column', $html);
    }

    public function test_text_lists_each_column_in_turn(): void
    {
        $media = Media::factory()->create(['path' => 'media/vaso.jpg']);

        $text = $this->render([
            $this->column(['media_id' => $media->id, 'alt' => 'Um vaso', 'button_label' => 'Ver vasos', 'button_url' => '/produtos']),
            $this->column(['title' => 'Copos', 'text' => 'Sopro **de vidro**.']),
        ])['text'];

        $this->assertStringContainsString(
            "VASOS\nFeitos à mão.\nVer vasos: https://loja.test/produtos\n\nCOPOS\nSopro de vidro.",
            $text,
        );
        $this->assertStringContainsString('Um vaso: https://loja.test/storage/media/vaso.jpg', $text);
    }

    public function test_the_buttons_go_through_click_tracking_when_it_is_on(): void
    {
        app(ClickTracking::class)->enable();

        $rendered = $this->render([
            $this->column(['button_label' => 'Ver vasos', 'button_url' => '/produtos/vasos']),
            $this->column(['button_label' => 'Fora', 'button_url' => 'https://exemplo.pt/x']),
        ]);

        $subscription = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $row = OutboundEmail::factory()->create([
            'email' => 'ana@exemplo.pt',
            'family' => EmailFamily::MARKETING,
            'kind' => OutboundEmail::KIND_NEWSLETTER,
            'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'source_id' => 1,
            'newsletter_subscription_id' => $subscription->id,
        ]);
        $subscriptions = app(Subscriptions::class);

        $mail = new NewsletterMail(
            'Campanha',
            'Novidades',
            $rendered['html'],
            $rendered['text'],
            $subscriptions->unsubscribeUrl($subscription),
            $subscriptions->preferencesUrl($subscription),
            EmailFamily::MARKETING,
        );

        $transport = new ScriptedTransport;
        Mail::extend('scripted', fn (): ScriptedTransport => $transport);
        config(['mail.mailers.scripted' => ['transport' => 'scripted'], 'mail.default' => 'scripted']);

        $this->assertTrue(app(OutboxDelivery::class)->deliver($row->id, fn (): ?string => null, fn (): NewsletterMail => $mail, 'Teste'));

        // O link do proprio site passa a /e/{token}; o de fora fica.
        $link = EmailLink::query()->where('outbound_email_id', $row->id)->where('url', 'https://loja.test/produtos/vasos')->sole();

        $html = (string) $transport->sent[0]->getHtmlBody();
        $this->assertStringContainsString('href="https://loja.test/e/'.$link->token.'"', $html);
        $this->assertStringNotContainsString('href="https://loja.test/produtos/vasos"', $html);
        $this->assertStringContainsString('href="https://exemplo.pt/x"', $html);
        $this->assertStringContainsString('Ver vasos: https://loja.test/e/'.$link->token, (string) $transport->sent[0]->getTextBody());
    }

    public function test_a_template_with_columns_is_saved_and_cleaned(): void
    {
        $template = app(EmailTemplates::class)->saveBlocks(
            null,
            'Com colunas',
            'Assunto',
            null,
            [$this->block([$this->column(['title' => '<i>Vasos</i>']), $this->column()])],
            0,
            null,
        );

        $this->assertSame('Vasos', $template->content['sections'][0]['columns'][0]['title']);
    }

    /** O email com colunas, gravado uma vez (os que nao tem colunas nao mudam). */
    public function test_an_email_with_columns_matches_its_fixture(): void
    {
        config(['app.name' => '12studio', 'shop.name' => '12studio']);
        $media = Media::factory()->create(['path' => 'media/vaso.jpg']);
        $newsletter = Newsletter::factory()->create([
            'preheader' => 'Três novidades',
            'sections' => [
                ['type' => 'heading', 'text' => 'Novidades de dezembro'],
                $this->block([
                    $this->column(['media_id' => $media->id, 'alt' => 'Um vaso', 'button_label' => 'Ver vasos', 'button_url' => '/produtos']),
                    $this->column(['title' => 'Copos', 'text' => "Sopro **de vidro**.\nUm a um."]),
                    $this->column(['title' => 'Pratos', 'button_label' => 'Ver pratos', 'button_url' => 'https://exemplo.pt/pratos']),
                ]),
            ],
        ]);

        $rendered = app(NewsletterRenderer::class)->render($newsletter);

        foreach (['html' => 'html', 'text' => 'txt'] as $part => $extension) {
            $path = base_path("tests/Fixtures/mail/newsletter/columns.{$extension}");
            $contents = (string) preg_replace('/© \d{4} /u', '© ANO ', $rendered[$part]);

            if (getenv('RECORD_MAIL_FIXTURES') === '1' && ! is_file($path)) {
                if (! is_dir(dirname($path))) {
                    mkdir(dirname($path), 0777, true);
                }

                file_put_contents($path, $contents);
            }

            $this->assertFileExists($path);
            $this->assertSame(file_get_contents($path), $contents, "O {$part} das colunas mudou.");
        }
    }

    public function test_the_editor_gets_the_media_of_the_column_images(): void
    {
        $media = Media::factory()->create();
        $other = Media::factory()->create();
        $sections = [$this->block([$this->column(['media_id' => $media->id]), $this->column(['media_id' => $other->id])])];
        $newsletter = Newsletter::factory()->create(['sections' => $sections]);
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.newsletter.edit', $newsletter))->assertInertia(fn (Assert $page) => $page
            ->has("knownMedia.{$media->id}")
            ->has("knownMedia.{$other->id}"));

        $template = app(EmailTemplates::class)->saveBlocks(null, 'Com colunas', 'Assunto', null, $sections, 0, null);

        $this->get(route('admin.newsletter.create', ['modelo' => $template->id]))->assertInertia(fn (Assert $page) => $page
            ->has("knownMedia.{$media->id}")
            ->has("knownMedia.{$other->id}"));
    }
}
