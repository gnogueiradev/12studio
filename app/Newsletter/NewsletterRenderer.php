<?php

namespace App\Newsletter;

use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Email\Locale\ProductNames;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\Product;
use App\Services\BrandSettings;
use App\Services\PromoCodeValidator;
use App\Services\StoreSettings;
use App\Support\LocalizedUrl;
use App\Support\PriceRange;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Collection;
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

    /**
     * O que empilha as colunas em ecras estreitos. So vai no cabecalho quando o
     * email tem colunas: os outros ficam como estavam.
     */
    private const COLUMNS_CSS = '<style>@media only screen and (max-width: 600px) { .newsletter-column { display: block !important; width: 100% !important; box-sizing: border-box !important; } }</style>';

    public function __construct(
        private Markdown $markdown,
        private BrandSettings $brand,
        private StoreSettings $store,
        private PromoCodeValidator $promoCodes,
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
        $products = $this->products($newsletter);
        $hasColumns = false;

        foreach ($newsletter->sections as $section) {
            // O que este tipo nao aceita (gravado por outro caminho) fica de
            // fora: um aviso de servico nunca leva cupao nem produtos.
            if (! in_array($section['type'] ?? null, $allowed, true)) {
                continue;
            }

            $rendered = match ($section['type']) {
                'heading' => $this->heading((string) ($section['text'] ?? '')),
                'text' => $this->text((string) ($section['html'] ?? '')),
                'image' => $this->image($section),
                'button' => $this->button((string) ($section['label'] ?? ''), (string) ($section['url'] ?? '')),
                'products' => $this->productGrid($this->productsOf($section, $products), $locale),
                'coupon' => $this->coupon((string) ($section['code'] ?? ''), (string) ($section['text'] ?? ''), $locale),
                'divider' => [
                    'html' => '<hr style="margin:24px 0;border:0;border-top:1px solid #e4e4e7;">',
                    'text' => '---',
                ],
                'columns' => $this->columns($section),
                default => null,
            };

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
            'head' => $hasColumns ? self::COLUMNS_CSS : '',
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

    /**
     * Tudo o que as seccoes de produtos pedem, numa so consulta, so o que esta
     * a venda.
     *
     * @return Collection<int, Product>
     */
    private function products(Newsletter $newsletter): Collection
    {
        $ids = collect($newsletter->sections)
            ->where('type', 'products')
            ->flatMap(fn (array $section): array => (array) ($section['product_ids'] ?? []))
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return new Collection;
        }

        return Product::query()
            ->visibleInStore()
            ->whereIn('id', $ids)
            ->with([
                'variants' => fn ($query) => $query->scopes('visibleInStore'),
                'images',
            ])
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  Collection<int, Product>  $products
     * @return Collection<int, Product>
     */
    private function productsOf(array $section, Collection $products): Collection
    {
        return collect((array) ($section['product_ids'] ?? []))
            ->map(fn (mixed $id): ?Product => $products->get((int) $id))
            ->filter()
            ->values();
    }

    /** @return array{html: string, text: string}|null */
    private function heading(string $text): ?array
    {
        if (trim($text) === '') {
            return null;
        }

        return [
            'html' => '<h2 style="margin:24px 0 8px;font-size:22px;line-height:1.3;">'.e($text).'</h2>',
            'text' => mb_strtoupper($text),
        ];
    }

    /** @return array{html: string, text: string}|null */
    private function text(string $html): ?array
    {
        $html = trim((string) preg_replace('/\n\s*\n/', "\n", $html));

        if ($html === '') {
            return null;
        }

        // Um link da montra escrito no editor (/produtos/x) e relativo, e o
        // email nao tem relativos: so o que comeca por uma barra (nao duas)
        // ganha o APP_URL. O resto fica como esta.
        $html = (string) preg_replace_callback(
            '/(<a\s[^>]*\bhref=")(\/(?!\/)[^"]*)"/i',
            fn (array $match): string => $match[1].$this->absolute($match[2]).'"',
            $html,
        );

        $text = preg_replace('/<a [^>]*href="([^"]*)"[^>]*>(.*?)<\/a>/is', '$2 ($1)', $html);
        $text = preg_replace('/<li[^>]*>/i', '- ', (string) $text);
        $text = preg_replace('/<br\s*\/?>|<\/(p|li|h2|h3|ul|ol|blockquote)>/i', "\n", (string) $text);
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES, 'UTF-8');

        return [
            'html' => '<div style="font-size:16px;line-height:1.6;">'.str_replace("\n", '', $html).'</div>',
            'text' => trim((string) preg_replace("/\n{2,}/", "\n", $text)),
        ];
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array{html: string, text: string}|null
     */
    private function image(array $section): ?array
    {
        $media = Media::query()->whereKey((int) ($section['media_id'] ?? 0))->first();

        if ($media === null) {
            return null;
        }

        $url = $this->absolute($media->url());
        $alt = (string) ($section['alt'] ?? '');

        return [
            'html' => '<div style="margin:16px 0;text-align:center;"><img src="'.e($url).'" alt="'.e($alt).'" width="560" style="display:block;width:100%;max-width:560px;height:auto;border:0;margin:0 auto;"></div>',
            'text' => $alt !== '' ? "{$alt}: {$url}" : $url,
        ];
    }

    /** @return array{html: string, text: string}|null */
    private function button(string $label, string $url): ?array
    {
        if ($label === '' || ! NewsletterSections::isAllowedUrl($url)) {
            return null;
        }

        $url = $this->absolute($url);

        return [
            'html' => $this->buttonHtml($label, $url, true),
            'text' => "{$label}: {$url}",
        ];
    }

    /** O botao: centrado no bloco proprio, a esquerda dentro de uma coluna. */
    private function buttonHtml(string $label, string $absoluteUrl, bool $centered): string
    {
        $table = $centered
            ? '<table role="presentation" align="center" style="margin:20px auto;">'
            : '<table role="presentation" style="margin:12px 0 0;">';

        return $table.'<tr><td style="border-radius:6px;background:#18181b;"><a href="'.e($absoluteUrl).'" style="display:inline-block;padding:12px 24px;color:#ffffff;font-weight:600;text-decoration:none;">'.e($label).'</a></td></tr></table>';
    }

    /**
     * As colunas lado a lado, numa tabela (o que os clientes de email aceitam);
     * as celulas empilham no telemovel pelo CSS do cabecalho. Uma coluna sem
     * nada para mostrar (a imagem foi apagada) sai; sem nenhuma, o bloco sai.
     *
     * @param  array<string, mixed>  $section
     * @return array{html: string, text: string}|null
     */
    private function columns(array $section): ?array
    {
        // A imagem enche a celula (506px de conteudo, menos 8px de cada lado
        // de cada coluna): 237px com duas, 152px com tres.
        $imageWidth = count((array) ($section['columns'] ?? [])) >= 3 ? 152 : 237;
        $columns = collect((array) ($section['columns'] ?? []))
            ->filter(fn (mixed $column): bool => is_array($column))
            ->map(fn (array $column): ?array => $this->column($column, $imageWidth))
            ->filter()
            ->values();

        if ($columns->isEmpty()) {
            return null;
        }

        $width = intdiv(100, $columns->count()).'%';
        $cells = $columns->map(fn (array $column): string => '<td class="newsletter-column" width="'.$width.'" valign="top" style="padding:8px;">'.$column['html'].'</td>')->implode('');

        return [
            'html' => '<table role="presentation" class="newsletter-columns" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:16px 0;"><tr>'.$cells.'</tr></table>',
            'text' => $columns->pluck('text')->implode("\n\n"),
        ];
    }

    /**
     * Uma coluna: imagem a toda a largura, titulo, texto (com o **negrito** e
     * as linhas) e o botao.
     *
     * @param  array<string, mixed>  $column
     * @return array{html: string, text: string}|null
     */
    private function column(array $column, int $imageWidth): ?array
    {
        $html = '';
        $lines = [];

        $media = filled($column['media_id'] ?? null) ? Media::query()->whereKey((int) $column['media_id'])->first() : null;

        if ($media !== null) {
            $url = $this->absolute($media->url());
            $alt = (string) ($column['alt'] ?? '');
            $html .= '<img src="'.e($url).'" alt="'.e($alt).'" width="'.$imageWidth.'" style="display:block;width:100%;height:auto;border:0;border-radius:6px;">';
            $lines[] = $alt !== '' ? "{$alt}: {$url}" : $url;
        }

        $title = trim((string) ($column['title'] ?? ''));

        if ($title !== '') {
            $html .= '<h3 style="margin:12px 0 4px;font-size:18px;line-height:1.3;">'.e($title).'</h3>';
            $lines[] = mb_strtoupper($title);
        }

        $text = trim((string) preg_replace('/\r\n?/', "\n", (string) ($column['text'] ?? '')));

        if ($text !== '') {
            // So o **negrito** e as linhas: o texto da coluna e simples.
            $bold = (string) preg_replace('/\*\*(.+?)\*\*/su', '<strong>$1</strong>', e($text));
            $html .= '<p style="margin:8px 0 0;font-size:16px;line-height:1.6;">'.str_replace("\n", '', nl2br($bold, false)).'</p>';
            $lines[] = (string) preg_replace('/\*\*(.+?)\*\*/su', '$1', $text);
        }

        $label = trim((string) ($column['button_label'] ?? ''));
        $link = trim((string) ($column['button_url'] ?? ''));

        if ($label !== '' && NewsletterSections::isAllowedUrl($link)) {
            $link = $this->absolute($link);
            $html .= $this->buttonHtml($label, $link, false);
            $lines[] = "{$label}: {$link}";
        }

        return $html === '' ? null : ['html' => $html, 'text' => implode("\n", $lines)];
    }

    /** @return array{html: string, text: string}|null */
    private function coupon(string $code, string $text, string $locale): ?array
    {
        if (trim($code) === '') {
            return null;
        }

        $check = $this->promoCodes->forEveryone($code);

        if (! $check->valid || $check->promoCode === null) {
            return null;
        }

        $promoCode = $check->promoCode;
        $until = $promoCode->expires_at === null ? null : MailFormat::date($promoCode->expires_at, $locale);
        $text = trim((string) preg_replace('/\r\n?/', "\n", $text));
        // As linhas viram <br>, sem nenhuma quebra no HTML: uma linha em
        // branco acabava o bloco de HTML do CommonMark a meio da tabela.
        $textHtml = str_replace("\n", '', nl2br(e($text), false));

        $html = '<table role="presentation" width="100%" style="margin:20px 0;border-collapse:separate;"><tr><td style="padding:20px;border:2px dashed #18181b;border-radius:8px;text-align:center;">'
            .($text !== '' ? '<p style="margin:0 0 8px;font-size:16px;line-height:1.5;">'.$textHtml.'</p>' : '')
            .'<p style="margin:0;font-size:24px;font-weight:700;letter-spacing:2px;color:#18181b;">'.e($promoCode->code).'</p>'
            .'<p style="margin:8px 0 0;font-size:14px;color:#52525b;">'.($until !== null
                ? __('emails.newsletter.issue.coupon_until', ['date' => $until], $locale)
                : __('emails.newsletter.issue.coupon_no_expiry', [], $locale)).'</p>'
            .'</td></tr></table>';

        $line = __('emails.newsletter.issue.coupon_line', [
            'code' => $promoCode->code,
            'validity' => $until !== null
                ? __('emails.newsletter.issue.coupon_line_until', ['date' => $until], $locale)
                : __('emails.newsletter.issue.coupon_line_no_expiry', [], $locale),
        ], $locale);

        return [
            'html' => $html,
            'text' => $text !== '' ? $text."\n".$line : $line,
        ];
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array{html: string, text: string}|null
     */
    private function productGrid(Collection $products, string $locale): ?array
    {
        if ($products->isEmpty()) {
            return null;
        }

        $rows = $products->chunk(2)->map(function (Collection $row) use ($locale): string {
            $cells = $row->map(fn (Product $product): string => '<td width="50%" valign="top" style="padding:8px;">'.$this->productCard($product, $locale).'</td>');

            if ($row->count() === 1) {
                $cells->push('<td width="50%"></td>');
            }

            return '<tr>'.$cells->implode('').'</tr>';
        })->implode('');

        $text = $products->map(fn (Product $product): string => ProductNames::of($product, $locale).' - '.$this->price($product, $locale).': '.$this->productUrl($product, $locale))->implode("\n");

        return [
            'html' => '<table role="presentation" class="newsletter-products" width="100%" style="margin:16px 0;">'.$rows.'</table>',
            'text' => $text,
        ];
    }

    private function productCard(Product $product, string $locale): string
    {
        $url = e($this->productUrl($product, $locale));
        $name = ProductNames::of($product, $locale);
        $image = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
        $picture = $image === null ? '' : '<a href="'.$url.'"><img src="'.e($this->absolute($image->url)).'" alt="'.e($name).'" width="260" style="display:block;width:100%;height:auto;border:0;border-radius:6px;"></a>';

        return $picture
            .'<p style="margin:8px 0 0;font-weight:600;"><a href="'.$url.'" style="color:#18181b;text-decoration:none;">'.e($name).'</a></p>'
            .'<p style="margin:2px 0 0;color:#52525b;">'.e($this->price($product, $locale)).'</p>';
    }

    private function price(Product $product, string $locale): string
    {
        $range = PriceRange::of($product->variants);

        if ($range->fromCents === null) {
            return '';
        }

        $amount = MailFormat::money($range->fromCents, $locale);

        return $range->varies() ? __('emails.newsletter.issue.from', ['amount' => $amount], $locale) : $amount;
    }

    /** A pagina do produto: na lingua de omissao sem prefixo, noutra com ele. */
    private function productUrl(Product $product, string $locale): string
    {
        return $this->absolute(LocalizedUrl::path('/produtos/'.$product->slug, $locale));
    }

    private function absolute(string $url): string
    {
        return str_starts_with($url, '/') && ! str_starts_with($url, '//')
            ? rtrim((string) config('app.url'), '/').$url
            : $url;
    }
}
