<?php

namespace App\Newsletter;

use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Email\Sections\SectionRenderer;
use App\Models\Newsletter;
use App\Services\BrandSettings;
use App\Services\StoreSettings;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Traits\Localizable;

/**
 * O email da newsletter, em html e em texto, a partir das seccoes. E o que se
 * pre-visualiza, o que vai no teste e o que o envio congela.
 *
 * Os produtos vem so por id: le-se aqui, na hora, o que esta a venda, pela
 * ordem escolhida. Links e imagens saem absolutos (APP_URL), porque um email
 * nao tem relativos. O link de saida e o marcador `__UNSUBSCRIBE_URL__`, que a
 * NewsletterMail troca por destinatario.
 *
 * O tipo da campanha decide o rodape (pela familia: o marketing escolhe os
 * temas ou sai, o cliente sai das ofertas, o aviso de servico nao tem saida)
 * e os blocos que entram (`CampaignType::blocks`).
 *
 * O cupao confere o codigo outra vez, aqui: o NewsletterSender::start
 * renderiza uma vez, e um codigo que deixou de servir entre gravar e enviar
 * sai como bloco vazio.
 *
 * A lingua (`$locale`, sem ela a de omissao) decide o texto fixo (rodape,
 * cupao, "desde"), os precos e as datas, os nomes dos produtos e o prefixo
 * dos links deles. O que o dono escreveu nas seccoes sai como esta.
 */
class NewsletterRenderer
{
    use Localizable;

    public const UNSUBSCRIBE_MARKER = '__UNSUBSCRIBE_URL__';

    /** O do centro de preferencias, trocado como o de sair. */
    public const PREFERENCES_MARKER = '__PREFERENCES_URL__';

    public function __construct(
        private Markdown $markdown,
        private BrandSettings $brand,
        private StoreSettings $store,
        private SectionRenderer $sections,
    ) {}

    /**
     * @return array{html: string, text: string}
     */
    public function render(Newsletter $newsletter, ?string $locale = null): array
    {
        $locale = filled($locale) ? $locale : (string) config('locales.default');

        // O `<html lang>` e o rodape da moldura seguem a lingua do email,
        // nunca a do pedido que o pediu.
        return $this->withLocale($locale, fn (): array => $this->renderIn($newsletter, $locale));
    }

    /**
     * @return array{html: string, text: string}
     */
    private function renderIn(Newsletter $newsletter, string $locale): array
    {
        $type = $newsletter->campaignType();
        $family = CampaignType::family($type);
        $allowed = CampaignType::blocks($type);
        $blocks = [];
        $lines = [];
        $products = $this->sections->products($newsletter->sections);
        $hasColumns = false;

        foreach ($newsletter->sections as $section) {
            // O que este tipo nao aceita (gravado por outro caminho) fica de
            // fora: um aviso de servico nunca leva cupao nem produtos.
            if (! in_array($section['type'] ?? null, $allowed, true)) {
                continue;
            }

            $rendered = $this->sections->render($section, $locale, $products);

            if ($rendered !== null) {
                $hasColumns = $hasColumns || $section['type'] === 'columns';
                $blocks[] = $rendered['html'];
                $lines[] = $rendered['text'];
            }
        }

        $brand = $this->brand->name();
        $contact = $this->store->toForm();
        $footerParts = array_values(array_filter([
            $brand,
            trim($contact['address']),
            trim($contact['contact_email']),
        ], fn (string $part): bool => $part !== ''));

        $html = $this->markdown->render('mail.newsletter.issue', [
            'preheader' => (string) $newsletter->preheader,
            'body' => implode("\n\n", $blocks),
            'footer' => implode(' · ', $footerParts),
            'family' => $family,
            'unsubscribeMarker' => self::UNSUBSCRIBE_MARKER,
            'preferencesMarker' => self::PREFERENCES_MARKER,
            'locale' => $locale,
            'head' => $hasColumns ? SectionRenderer::COLUMNS_CSS : '',
        ]);

        $text = implode("\n\n", [
            ...$lines,
            '--',
            implode("\n", $footerParts),
            ...$this->textFooter($family, $locale),
        ]);

        return [
            'html' => trim((string) $html),
            'text' => trim((string) preg_replace("/\n{3,}/", "\n\n", $text)),
        ];
    }

    /**
     * As linhas de saida do texto, pela familia: o marketing escolhe os temas
     * ou sai da newsletter, o cliente sai das ofertas, e o aviso de servico
     * (transacional) nao tem saida.
     *
     * @return list<string>
     */
    private function textFooter(string $family, string $locale): array
    {
        return match ($family) {
            EmailFamily::MARKETING => [
                __('emails.newsletter.issue.text_preferences', ['url' => self::PREFERENCES_MARKER], $locale),
                __('emails.newsletter.issue.text_unsubscribe', ['url' => self::UNSUBSCRIBE_MARKER], $locale),
            ],
            EmailFamily::CUSTOMER => [__('emails.newsletter.issue.text_offers', ['url' => self::UNSUBSCRIBE_MARKER], $locale)],
            default => [],
        };
    }
}
