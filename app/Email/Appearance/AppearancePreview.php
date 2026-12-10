<?php

namespace App\Email\Appearance;

use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mail\EmailAppearanceSampleMail;
use App\Services\EmailAppearance;

/**
 * Um email em HTML com um aspeto por gravar: o de exemplo
 * (`EmailAppearanceSampleMail`, um pouco de tudo) ou um template do catalogo
 * com os dados de exemplo (`TemplatePreview`, nunca uma pessoa real). Nada se
 * grava: o aspeto so vale durante o render (`EmailAppearance::trying`).
 *
 * @phpstan-import-type Appearance from EmailAppearance
 */
final class AppearancePreview
{
    /** O email de exemplo, em vez de um template. */
    public const SAMPLE = 'amostra';

    public function __construct(
        private EmailAppearance $appearance,
        private TemplatePreview $templates,
    ) {}

    /**
     * Os emails que a pre-visualizacao mostra: a amostra e os templates.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function choices(): array
    {
        $choices = [['value' => self::SAMPLE, 'label' => 'Exemplo com tudo']];

        foreach (TemplateCatalog::all() as $definition) {
            $choices[] = ['value' => $definition->key, 'label' => $definition->label];
        }

        return $choices;
    }

    public static function isChoice(string $email): bool
    {
        return $email === self::SAMPLE || array_key_exists($email, TemplateCatalog::all());
    }

    /**
     * @param  Appearance  $appearance  ja validado
     * @return array{subject: string, html: string}
     */
    public function render(array $appearance, string $email = self::SAMPLE): array
    {
        return $this->appearance->trying($appearance, function () use ($email): array {
            // O Mailable monta-se dentro do `trying`: as seccoes leem o aspeto
            // ao montar, o tema ao renderizar.
            $mail = $email === self::SAMPLE
                ? new EmailAppearanceSampleMail
                : $this->templates->build($email, null)['mail'];

            $html = (string) $mail->render();

            return ['subject' => (string) $mail->subject, 'html' => $html];
        });
    }
}
