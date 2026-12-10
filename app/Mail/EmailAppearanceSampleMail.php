<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Email\Sections\SectionRenderer;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Services\BrandSettings;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/**
 * O email de exemplo da pre-visualizacao do aspeto dos emails (backoffice e
 * `email_appearance_save` do MCP): um bocado de cada coisa que os emails da
 * loja usam (titulo, texto, link, botao, caixa, tabela, seccoes das
 * newsletters e o texto pequeno do fim), com texto fixo e sem ninguem real.
 * So se renderiza: nunca se envia.
 */
class EmailAppearanceSampleMail extends Mailable
{
    use DeclaresEmailFamily;

    protected function emailFamily(): string
    {
        return EmailFamily::INTERNAL;
    }

    protected function emailKind(): string
    {
        return 'email_appearance_sample';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Exemplo do aspeto dos emails — '.app(BrandSettings::class)->name(),
        );
    }

    public function content(): Content
    {
        $renderer = app(SectionRenderer::class);
        $sections = [
            ['type' => 'divider'],
            ['type' => 'heading', 'text' => 'Uma secção de newsletter'],
            ['type' => 'text', 'html' => '<p>As secções das newsletters e dos layouts das automações seguem o mesmo aspeto: o título, o texto e o botão.</p>'],
            ['type' => 'button', 'label' => 'Ver as novidades', 'url' => '/produtos'],
            ['type' => 'columns', 'columns' => [
                ['title' => 'Vasos', 'text' => 'Feitos **à mão**, camada a camada.', 'button_label' => 'Ver vasos', 'button_url' => '/produtos'],
                ['title' => 'Candeeiros', 'text' => 'Luz quente para a sala.', 'button_label' => 'Ver candeeiros', 'button_url' => '/produtos'],
            ]],
        ];

        // Cada seccao numa linha so, na coluna 0, com uma linha em branco a
        // seguir: o CommonMark deixa-a como esta (como no layout das automacoes).
        $html = collect($sections)
            ->map(fn (array $section): ?array => $renderer->render($section, 'pt', new Collection))
            ->filter()
            ->map(fn (array $section): string => $section['html'])
            ->implode("\n\n");

        return new Content(
            markdown: 'mail.appearance.sample',
            with: [
                'shopUrl' => rtrim((string) config('app.url'), '/'),
                'sectionsHtml' => $html,
                'head' => SectionRenderer::COLUMNS_CSS,
            ],
        );
    }
}
