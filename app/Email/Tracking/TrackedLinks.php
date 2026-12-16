<?php

namespace App\Email\Tracking;

use App\Email\EmailFamily;
use App\Models\EmailLink;
use App\Models\OutboundEmail;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mime\Email;

/**
 * Os links com token da caixa de saida: na hora de sair, cada link para o
 * proprio site de um email `marketing` ou `customer` passa a `/e/{token}`
 * (um `EmailLink` por URL e por email), no HTML e no texto.
 *
 * Nunca mudam:
 * - os links para fora (outro host), os `mailto:` e os relativos;
 * - a saida e as preferencias (`newsletter/sair`, `email/preferencias`,
 *   `ofertas/sair`, com ou sem o prefixo `/{xx}` da lingua), nem no corpo nem
 *   no `List-Unsubscribe` (os cabecalhos nao se tocam);
 * - o proprio `/e/`;
 * - o PDF da fatura (`fatura/{id}/{assinatura}`), um link com segredo;
 * - as imagens e os outros atributos que nao sao `href`.
 *
 * Os links vem dos `href` do HTML, com as entidades descodificadas: o URL
 * guardado e o que o Mailable montou (`&amp;` volta a `&`). Cada URL troca-se
 * de uma so passagem, so quando o URL acaba ali (o link da loja nunca se
 * troca dentro do link de saida, que comeca por ele).
 */
final class TrackedLinks
{
    /** As familias medidas: os transacionais e os pedidos nunca. */
    private const FAMILIES = [EmailFamily::MARKETING, EmailFamily::CUSTOMER, EmailFamily::REMINDER];

    /** O caminho (ja sem o do APP_URL) dos links que nunca mudam. */
    private const KEPT_PATHS = '#^(?:/[a-z]{2})?/(?:newsletter/sair|email/preferencias|ofertas/sair|lembretes/sair|avaliar-compra|fatura/[0-9]+|e)(?:/|$)#i';

    /** O valor de cada `href`, entre aspas. */
    private const HREF = '/\bhref\s*=\s*(["\'])(.*?)\1/is';

    /** O texto antes do valor de um `href`. */
    private const HREF_BEFORE = '/\bhref\s*=\s*["\']?\s*$/i';

    public function __construct(private ClickTracking $tracking) {}

    /**
     * A medicao ligada, um email `marketing` ou `customer`, e uma linha com
     * origem (newsletter, automacao). Um email direto nunca.
     */
    public function applies(OutboundEmail $row): bool
    {
        return in_array($row->family, self::FAMILIES, true)
            && $row->source_type !== null
            && $this->tracking->enabled();
    }

    /** O link que sai no email: so o token, sem o id da linha nem o URL. */
    public function url(EmailLink $link): string
    {
        return rtrim((string) config('app.url'), '/').'/e/'.$link->token;
    }

    /**
     * Troca os links para o proprio site do HTML e do texto da mensagem. Um
     * erro (a BD bloqueada a gravar um link) sobe: o email nao sai sem
     * medicao, e a caixa de saida devolve a linha a fila.
     */
    public function rewrite(OutboundEmail $row, Email $message): void
    {
        $html = $this->body($message->getHtmlBody());

        if ($html === null) {
            return;
        }

        /** @var array<string, list<string>> $literals o URL e as formas em que aparece nos `href` */
        $literals = [];
        preg_match_all(self::HREF, $html, $matches);

        foreach ($matches[2] as $literal) {
            $literal = trim($literal);
            $url = html_entity_decode($literal, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if ($this->tracks($url)) {
                $literals[$url][] = $literal;
            }
        }

        if ($literals === []) {
            return;
        }

        $inHtml = [];
        $inText = [];

        foreach ($literals as $url => $forms) {
            $url = (string) $url;
            $tracked = $this->url($this->linkFor($row, $url));

            // No HTML, cru ou codificado (o `&amp;` dos links assinados).
            foreach ([$url, htmlspecialchars($url, ENT_QUOTES, 'UTF-8'), ...$forms] as $form) {
                $inHtml[$form] = $tracked;
            }

            $inText[$url] = $tracked;
        }

        $message->html($this->replace($html, $inHtml, true), $message->getHtmlCharset() ?? 'utf-8');

        $text = $this->body($message->getTextBody());

        if ($text !== null) {
            $message->text($this->replace($text, $inText, false), $message->getTextCharset() ?? 'utf-8');
        }
    }

    /**
     * Um link `http`/`https` para o host do APP_URL, fora da saida, das
     * preferencias e do `/e/`.
     */
    private function tracks(string $url): bool
    {
        if (! self::isShopUrl($url)) {
            return false;
        }

        $parts = (array) parse_url($url);
        $shop = (array) parse_url((string) config('app.url'));

        $path = $parts['path'] ?? '/';
        $base = rtrim($shop['path'] ?? '', '/');

        // Um APP_URL com caminho: os caminhos contam a partir dele.
        if ($base !== '') {
            if ($path !== $base && ! str_starts_with($path, $base.'/')) {
                return false;
            }

            $path = substr($path, strlen($base));
        }

        return preg_match(self::KEPT_PATHS, $path === '' ? '/' : $path) !== 1;
    }

    /**
     * Um URL `http`/`https` para o host do APP_URL, tal como o browser o le.
     * O `parse_url` e o browser discordam em `https://mau.tld\@loja.pt/`
     * (o PHP ve `loja.pt`, o browser vai para `mau.tld`): fora o `\`, os
     * espacos e caracteres de controlo, e qualquer `user:pass@`. Usado ao
     * gravar o link e outra vez antes de o seguir no `/e/`.
     */
    public static function isShopUrl(string $url): bool
    {
        if (preg_match('/[\\\\\s\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        $shop = parse_url((string) config('app.url'));

        if (! is_array($parts) || ! is_array($shop) || ! isset($parts['scheme'], $parts['host'], $shop['host'])) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            && strcasecmp($parts['host'], $shop['host']) === 0;
    }

    /** O link deste URL neste email: o mesmo em cada tentativa. */
    private function linkFor(OutboundEmail $row, string $url): EmailLink
    {
        return EmailLink::query()->firstOrCreate(
            ['outbound_email_id' => $row->id, 'url_hash' => EmailLink::hashOf($url)],
            ['url' => $url, 'token' => Str::random(EmailLink::TOKEN_LENGTH)],
        );
    }

    /**
     * Troca cada forma pelo link com token, de uma so passagem (o que ja foi
     * trocado nao se volta a ver), do URL mais comprido para o mais curto, e
     * so quando o URL acaba ali: o que vem antes e depois nao pode continuar
     * o URL. No HTML, so nos `href` e no texto visivel (uma imagem com o
     * mesmo URL nunca conta como clique).
     *
     * @param  array<string, string>  $map
     */
    private function replace(string $body, array $map, bool $html): string
    {
        $forms = array_map('strval', array_keys($map));
        usort($forms, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $alternatives = implode('|', array_map(fn (string $form): string => preg_quote($form, '~'), $forms));
        $pattern = '~(?<![^\s"\'<>(\[])('.$alternatives.')(?=$|[\s"\'<>)\]]|[.,;:!?](?:\s|$))~';

        // Os pedacos alternam: texto, URL, texto, URL, ... (os impares sao os URLs).
        $parts = preg_split($pattern, $body, -1, PREG_SPLIT_DELIM_CAPTURE);

        // O padrao cresce com o numero de links diferentes do email (uma
        // alternativa por forma de cada URL). Umas centenas de links compridos
        // podem passar o limite do PCRE; ai o preg_split falha e o envio para,
        // de proposito (R2: com a medicao ligada, nunca sai um email sem os
        // links trocados). A linha volta a fila e o erro chega ao alerta.
        if ($parts === false) {
            throw new RuntimeException('Os links do email nao se trocaram.');
        }

        $result = '';

        foreach ($parts as $index => $part) {
            if ($index % 2 === 1 && ! ($html && $this->insideOtherAttribute($result))) {
                $part = $map[$part];
            }

            $result .= $part;
        }

        return $result;
    }

    /**
     * Dentro de uma etiqueta, mas fora do valor de um `href` (o `src` de uma
     * imagem, um `style`): o HTML antes ainda nao fechou o `<`.
     */
    private function insideOtherAttribute(string $before): bool
    {
        $opened = strrpos($before, '<');
        $closed = strrpos($before, '>');

        if ($opened === false || ($closed !== false && $closed > $opened)) {
            return false;
        }

        return preg_match(self::HREF_BEFORE, substr($before, -64)) !== 1;
    }

    /**
     * O corpo como texto (o Symfony aceita um stream). Null sem esta parte.
     *
     * @param  resource|string|null  $body
     */
    private function body(mixed $body): ?string
    {
        if ($body === null || is_string($body)) {
            return $body;
        }

        $contents = stream_get_contents($body, -1, 0);

        return $contents === false
            ? throw new RuntimeException('O corpo do email nao se leu.')
            : $contents;
    }
}
