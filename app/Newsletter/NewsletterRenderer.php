<?php

namespace App\Newsletter;

use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\Product;
use App\Services\BrandSettings;
use App\Services\PromoCodeValidator;
use App\Services\StoreSettings;
use App\Support\PriceRange;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Collection;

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
 */
class NewsletterRenderer
{
    public const UNSUBSCRIBE_MARKER = '__UNSUBSCRIBE_URL__';

    /** O do centro de preferencias, trocado como o de sair. */
    public const PREFERENCES_MARKER = '__PREFERENCES_URL__';

    public function __construct(
        private Markdown $markdown,
        private BrandSettings $brand,
        private StoreSettings $store,
        private PromoCodeValidator $promoCodes,
    ) {}

    /**
     * @return array{html: string, text: string}
     */
    public function render(Newsletter $newsletter): array
    {
        $type = $newsletter->campaignType();
        $family = CampaignType::family($type);
        $allowed = CampaignType::blocks($type);
        $blocks = [];
        $lines = [];
        $products = $this->products($newsletter);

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
                'products' => $this->productGrid($this->productsOf($section, $products)),
                'coupon' => $this->coupon((string) ($section['code'] ?? ''), (string) ($section['text'] ?? '')),
                'divider' => [
                    'html' => '<hr style="margin:24px 0;border:0;border-top:1px solid #e4e4e7;">',
                    'text' => '---',
                ],
                default => null,
            };

            if ($rendered !== null) {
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
        ]);

        $text = implode("\n\n", [
            ...$lines,
            '--',
            implode("\n", $footerParts),
            ...$this->textFooter($family),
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
    private function textFooter(string $family): array
    {
        return match ($family) {
            EmailFamily::MARKETING => [
                'Escolher os temas: '.self::PREFERENCES_MARKER,
                'Não queres receber mais? Sai aqui: '.self::UNSUBSCRIBE_MARKER,
            ],
            EmailFamily::CUSTOMER => ['Não queres receber mais ofertas? Sai aqui: '.self::UNSUBSCRIBE_MARKER],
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
            'html' => '<table role="presentation" align="center" style="margin:20px auto;"><tr><td style="border-radius:6px;background:#18181b;"><a href="'.e($url).'" style="display:inline-block;padding:12px 24px;color:#ffffff;font-weight:600;text-decoration:none;">'.e($label).'</a></td></tr></table>',
            'text' => "{$label}: {$url}",
        ];
    }

    /** @return array{html: string, text: string}|null */
    private function coupon(string $code, string $text): ?array
    {
        if (trim($code) === '') {
            return null;
        }

        $check = $this->promoCodes->forEveryone($code);

        if (! $check->valid || $check->promoCode === null) {
            return null;
        }

        $promoCode = $check->promoCode;
        $until = $promoCode->expires_at?->format('d/m/Y');
        $text = trim((string) preg_replace('/\r\n?/', "\n", $text));
        // As linhas viram <br>, sem nenhuma quebra no HTML: uma linha em
        // branco acabava o bloco de HTML do CommonMark a meio da tabela.
        $textHtml = str_replace("\n", '', nl2br(e($text), false));

        $html = '<table role="presentation" width="100%" style="margin:20px 0;border-collapse:separate;"><tr><td style="padding:20px;border:2px dashed #18181b;border-radius:8px;text-align:center;">'
            .($text !== '' ? '<p style="margin:0 0 8px;font-size:16px;line-height:1.5;">'.$textHtml.'</p>' : '')
            .'<p style="margin:0;font-size:24px;font-weight:700;letter-spacing:2px;color:#18181b;">'.e($promoCode->code).'</p>'
            .'<p style="margin:8px 0 0;font-size:14px;color:#52525b;">'.($until !== null ? 'Válido até '.$until : 'Sem validade').'</p>'
            .'</td></tr></table>';

        $line = 'Código: '.$promoCode->code.' ('.($until !== null ? 'válido até '.$until : 'sem validade').')';

        return [
            'html' => $html,
            'text' => $text !== '' ? $text."\n".$line : $line,
        ];
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array{html: string, text: string}|null
     */
    private function productGrid(Collection $products): ?array
    {
        if ($products->isEmpty()) {
            return null;
        }

        $rows = $products->chunk(2)->map(function (Collection $row): string {
            $cells = $row->map(fn (Product $product): string => '<td width="50%" valign="top" style="padding:8px;">'.$this->productCard($product).'</td>');

            if ($row->count() === 1) {
                $cells->push('<td width="50%"></td>');
            }

            return '<tr>'.$cells->implode('').'</tr>';
        })->implode('');

        $text = $products->map(fn (Product $product): string => $product->name.' - '.$this->price($product).': '.$this->productUrl($product))->implode("\n");

        return [
            'html' => '<table role="presentation" class="newsletter-products" width="100%" style="margin:16px 0;">'.$rows.'</table>',
            'text' => $text,
        ];
    }

    private function productCard(Product $product): string
    {
        $url = e($this->productUrl($product));
        $image = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
        $picture = $image === null ? '' : '<a href="'.$url.'"><img src="'.e($this->absolute($image->url)).'" alt="'.e($product->name).'" width="260" style="display:block;width:100%;height:auto;border:0;border-radius:6px;"></a>';

        return $picture
            .'<p style="margin:8px 0 0;font-weight:600;"><a href="'.$url.'" style="color:#18181b;text-decoration:none;">'.e($product->name).'</a></p>'
            .'<p style="margin:2px 0 0;color:#52525b;">'.e($this->price($product)).'</p>';
    }

    private function price(Product $product): string
    {
        $range = PriceRange::of($product->variants);

        if ($range->fromCents === null) {
            return '';
        }

        $amount = number_format($range->fromCents / 100, 2, ',', ' ').' €';

        return $range->varies() ? "desde {$amount}" : $amount;
    }

    private function productUrl(Product $product): string
    {
        return $this->absolute('/produtos/'.$product->slug);
    }

    private function absolute(string $url): string
    {
        return str_starts_with($url, '/') && ! str_starts_with($url, '//')
            ? rtrim((string) config('app.url'), '/').$url
            : $url;
    }
}
