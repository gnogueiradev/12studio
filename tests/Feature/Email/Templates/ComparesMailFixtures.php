<?php

namespace Tests\Feature\Email\Templates;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Markdown;

/**
 * Os instantaneos dos emails de hoje: o HTML do `render()` e o texto simples,
 * gravados antes de os emails passarem a ler o template. Sem gravacoes, o que
 * sai tem de ser igual, byte a byte.
 *
 * Gravam-se com `RECORD_MAIL_FIXTURES=1` (so antes de mexer nos emails); sem
 * isso, comparam-se. O ano do rodape (`date('Y')`, que o `setTestNow` nao
 * fixa) e a unica coisa que se normaliza.
 */
trait ComparesMailFixtures
{
    /**
     * Valores fixos para o cabecalho, o rodape e o idioma, venha o `.env` de
     * onde vier.
     */
    protected function fixMailEnvironment(): void
    {
        config([
            'app.url' => 'https://loja.test',
            'app.name' => '12studio',
            'shop.name' => '12studio',
        ]);
        app()->setLocale('pt');
    }

    /**
     * @return array{html: string, text: string}
     */
    protected function renderMail(Mailable $mail): array
    {
        // O render() hidrata o content(): so depois o buildViewData() tem os dados da vista.
        $html = (string) $mail->render();
        $text = (string) app(Markdown::class)->renderText((string) $mail->markdown, $mail->buildViewData());

        return ['html' => $this->withoutYear($html), 'text' => $this->withoutYear($text)];
    }

    protected function assertMatchesMailFixture(Mailable $mail, string $name): void
    {
        $rendered = $this->renderMail($mail);

        foreach (['html' => 'html', 'text' => 'txt'] as $part => $extension) {
            $path = base_path("tests/Fixtures/mail/{$name}.{$extension}");

            if (getenv('RECORD_MAIL_FIXTURES') === '1') {
                if (! is_dir(dirname($path))) {
                    mkdir(dirname($path), 0777, true);
                }

                file_put_contents($path, $rendered[$part]);
            }

            $this->assertFileExists($path, "Falta o instantaneo {$name}.{$extension}.");
            $this->assertSame(file_get_contents($path), $rendered[$part], "O {$part} de {$name} mudou.");
        }
    }

    private function withoutYear(string $contents): string
    {
        return (string) preg_replace('/© \d{4} /u', '© ANO ', $contents);
    }
}
