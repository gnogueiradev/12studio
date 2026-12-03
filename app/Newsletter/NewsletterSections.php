<?php

namespace App\Newsletter;

use App\Campaigns\CampaignType;
use App\Models\Media;
use App\Models\Product;
use App\Models\PromoCode;
use App\Services\PromoCodeValidator;
use Illuminate\Validation\ValidationException;
use Mews\Purifier\Facades\Purifier;

/**
 * Valida e limpa as seccoes de uma newsletter antes de as gravar. O que sai
 * daqui e o que o NewsletterRenderer poe no email, por isso nada passa sem ser
 * conhecido: tipos e campos fixos, rich text pelo HTMLPurifier (perfil `page`)
 * e links so internos (`/...`) ou https. Os erros vem com o caminho do campo
 * ("sections.3.url"), para o editor os por ao lado dele.
 *
 * O cupao so leva um codigo publico que sirva hoje (PromoCodeValidator::
 * forEveryone); o NewsletterRenderer volta a confirmar quando a newsletter
 * comeca a sair.
 *
 * Cada tipo de campanha so aceita os blocos de `CampaignType::blocks` (o
 * aviso de servico nao leva cupao nem produtos): um bloco de fora da erro em
 * `sections.N.type`.
 */
class NewsletterSections
{
    public const MAX_SECTIONS = 30;

    public const MAX_PRODUCTS = 6;

    public const MAX_COUPON_TEXT = 200;

    public const MIN_COLUMNS = 2;

    public const MAX_COLUMNS = 3;

    public const MAX_COLUMN_TITLE = 80;

    public const MAX_COLUMN_TEXT = 400;

    public const MAX_COLUMN_BUTTON_LABEL = 40;

    public const TYPES = ['heading', 'text', 'image', 'button', 'products', 'coupon', 'divider', 'columns'];

    /**
     * A forma de cada seccao, para as descricoes das ferramentas do MCP (o
     * `campaign_save_draft` e o layout do `template_save`). Nao fala em
     * campanhas: serve aos dois.
     */
    public const SECTION_SHAPES = '{"type":"heading","text"}, {"type":"text","html"}, {"type":"image","media_id","alt"}, {"type":"button","label","url"} (url a começar por / ou https://), {"type":"products","product_ids":[1 a 6]}, {"type":"coupon","code","text"} (um código público válido), {"type":"divider"}, {"type":"columns","columns":[2 ou 3 colunas, cada uma com pelo menos "media_id" (imagem da biblioteca), "title" (até 80) ou "text" (até 400, com **negrito**); opcionais "alt" e o botão, que leva "button_label" (até 40) e "button_url" (/ ou https://), os dois]}';

    /** Um bloco que existe, mas que este tipo de campanha nao aceita. */
    public const BLOCK_NOT_FOR_TYPE = 'Este bloco não serve neste tipo de campanha.';

    /**
     * @param  array<mixed>  $sections
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException
     */
    public static function clean(array $sections, string $type = CampaignType::NEWSLETTER): array
    {
        return self::cleanAllowed(
            $sections,
            CampaignType::blocks($type),
            'sections',
            'Uma newsletter tem no máximo '.self::MAX_SECTIONS.' secções.',
            self::BLOCK_NOT_FOR_TYPE,
        );
    }

    /**
     * A mesma validacao com a lista de tipos dada (os layouts dos templates
     * das automacoes usam-na com o caminho `layout`). Os erros levam o
     * caminho "{$path}.N.campo"; as mensagens do caminho `layout` nao falam
     * de campanhas nem de newsletters.
     *
     * @param  array<mixed>  $sections
     * @param  list<string>  $allowed
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException
     */
    public static function cleanAllowed(
        array $sections,
        array $allowed,
        string $path = 'layout',
        string $tooMany = 'Um layout tem no máximo 30 secções.',
        string $notAllowed = 'Este bloco não serve neste template.',
    ): array {
        if (count($sections) > self::MAX_SECTIONS) {
            throw ValidationException::withMessages([$path => $tooMany]);
        }

        $errors = [];
        $clean = [];

        foreach (array_values($sections) as $index => $section) {
            $at = "{$path}.{$index}";

            if (! is_array($section) || ! in_array($section['type'] ?? null, self::TYPES, true)) {
                $errors["{$at}.type"] = 'Este tipo de secção não existe.';

                continue;
            }

            if (! in_array($section['type'], $allowed, true)) {
                $errors["{$at}.type"] = $notAllowed;

                continue;
            }

            $clean[] = match ($section['type']) {
                'heading' => self::heading($section, $at, $errors),
                'text' => self::text($section),
                'image' => self::image($section, $at, $errors),
                'button' => self::button($section, $at, $errors),
                'products' => self::products($section, $at, $errors),
                'coupon' => self::coupon($section, $at, $errors),
                'divider' => ['type' => 'divider'],
                'columns' => self::columns($section, $at, $errors),
            };
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private static function heading(array $section, string $path, array &$errors): array
    {
        $text = self::string($section['text'] ?? null);

        if ($text === '' || mb_strlen($text) > 150) {
            $errors["{$path}.text"] = 'O título tem de ter entre 1 e 150 caracteres.';
        }

        return ['type' => 'heading', 'text' => $text];
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>
     */
    private static function text(array $section): array
    {
        $html = is_string($section['html'] ?? null) ? $section['html'] : '';

        return ['type' => 'text', 'html' => trim((string) Purifier::clean($html, 'page'))];
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private static function image(array $section, string $path, array &$errors): array
    {
        $mediaId = self::mediaId($section['media_id'] ?? null, true, "{$path}.media_id", $errors);
        $alt = self::alt($section['alt'] ?? null, $path, $errors);

        return ['type' => 'image', 'media_id' => $mediaId, 'alt' => $alt];
    }

    /**
     * A imagem da biblioteca (so as de la servem, nunca um endereco de fora).
     * Com `$required` falso, vazio e aceite e fica null.
     *
     * @param  array<string, string>  $errors
     */
    private static function mediaId(mixed $value, bool $required, string $key, array &$errors): ?int
    {
        if (! $required && ($value === null || $value === '')) {
            return null;
        }

        $mediaId = filter_var($value, FILTER_VALIDATE_INT);

        if ($mediaId === false || ! Media::query()->whereKey($mediaId)->exists()) {
            $errors[$key] = 'Escolhe uma imagem da biblioteca.';

            return $mediaId === false ? null : $mediaId;
        }

        return $mediaId;
    }

    /** @param  array<string, string>  $errors */
    private static function alt(mixed $value, string $path, array &$errors): string
    {
        $alt = self::string($value);

        if (mb_strlen($alt) > 150) {
            $errors["{$path}.alt"] = 'O texto alternativo tem no máximo 150 caracteres.';
        }

        return $alt;
    }

    /**
     * Duas ou tres colunas lado a lado. Cada uma leva imagem, titulo ou texto
     * (pelo menos um) e, se quiser, um botao (etiqueta e endereco, os dois).
     *
     * @param  array<string, mixed>  $section
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private static function columns(array $section, string $path, array &$errors): array
    {
        $raw = $section['columns'] ?? null;
        $raw = is_array($raw) ? array_values($raw) : [];

        if (count($raw) < self::MIN_COLUMNS || count($raw) > self::MAX_COLUMNS) {
            $errors["{$path}.columns"] = 'Escolhe '.self::MIN_COLUMNS.' ou '.self::MAX_COLUMNS.' colunas.';

            return ['type' => 'columns', 'columns' => []];
        }

        $columns = [];

        foreach ($raw as $index => $column) {
            $before = $errors;
            $columns[] = self::column(is_array($column) ? $column : [], "{$path}.columns.{$index}", $errors);

            // Quem le o erro sem ver o formulario (o MCP) fica a saber qual.
            foreach (array_diff_key($errors, $before) as $key => $message) {
                $errors[$key] = 'Coluna '.($index + 1).': '.$message;
            }
        }

        return ['type' => 'columns', 'columns' => $columns];
    }

    /**
     * @param  array<string, mixed>  $column
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private static function column(array $column, string $path, array &$errors): array
    {
        $mediaId = self::mediaId($column['media_id'] ?? null, false, "{$path}.media_id", $errors);
        $alt = self::alt($column['alt'] ?? null, $path, $errors);
        $title = self::string($column['title'] ?? null);
        $text = (string) preg_replace('/\r\n?/', "\n", self::string($column['text'] ?? null));
        $label = self::string($column['button_label'] ?? null);
        $url = self::string($column['button_url'] ?? null);

        if (mb_strlen($title) > self::MAX_COLUMN_TITLE) {
            $errors["{$path}.title"] = 'O título da coluna tem no máximo '.self::MAX_COLUMN_TITLE.' caracteres.';
        }

        if (mb_strlen($text) > self::MAX_COLUMN_TEXT) {
            $errors["{$path}.text"] = 'O texto da coluna tem no máximo '.self::MAX_COLUMN_TEXT.' caracteres.';
        }

        if (mb_strlen($label) > self::MAX_COLUMN_BUTTON_LABEL) {
            $errors["{$path}.button_label"] = 'O texto do botão tem no máximo '.self::MAX_COLUMN_BUTTON_LABEL.' caracteres.';
        } elseif ($label === '' && $url !== '') {
            $errors["{$path}.button_label"] = 'O botão precisa de texto.';
        }

        if ($url !== '' || $label !== '') {
            if (! self::isAllowedUrl($url)) {
                $errors["{$path}.button_url"] = 'O endereço tem de começar por / (uma página da loja) ou por https://.';
            }
        }

        if ($mediaId === null && $title === '' && $text === '' && ! isset($errors["{$path}.media_id"])) {
            $errors[$path] = 'Cada coluna leva uma imagem, um título ou um texto.';
        }

        return [
            'media_id' => $mediaId,
            'alt' => $alt,
            'title' => $title,
            'text' => $text,
            'button_label' => $label,
            'button_url' => $url,
        ];
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private static function button(array $section, string $path, array &$errors): array
    {
        $label = self::string($section['label'] ?? null);
        $url = self::string($section['url'] ?? null);

        if ($label === '' || mb_strlen($label) > 60) {
            $errors["{$path}.label"] = 'O texto do botão tem de ter entre 1 e 60 caracteres.';
        }

        if (! self::isAllowedUrl($url)) {
            $errors["{$path}.url"] = 'O endereço tem de começar por / (uma página da loja) ou por https://.';
        }

        return ['type' => 'button', 'label' => $label, 'url' => $url];
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private static function products(array $section, string $path, array &$errors): array
    {
        $raw = $section['product_ids'] ?? null;
        $ids = [];

        if (is_array($raw)) {
            foreach ($raw as $id) {
                $int = filter_var($id, FILTER_VALIDATE_INT);

                if ($int === false || $int < 1) {
                    $ids = [];
                    $raw = null;

                    break;
                }

                $ids[$int] = $int;
            }
        }

        $ids = array_values($ids);

        if ($raw === null || $ids === [] || count($ids) > self::MAX_PRODUCTS) {
            $errors["{$path}.product_ids"] = 'Escolhe entre 1 e '.self::MAX_PRODUCTS.' produtos.';
        } elseif (Product::query()->whereIn('id', $ids)->count() !== count($ids)) {
            $errors["{$path}.product_ids"] = 'Há produtos que já não existem.';
        }

        return ['type' => 'products', 'product_ids' => $ids];
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private static function coupon(array $section, string $path, array &$errors): array
    {
        $code = PromoCode::normalizeCode(self::string($section['code'] ?? null));
        // As linhas do texto ficam (o renderer faz delas <br>), sempre com \n.
        $text = (string) preg_replace('/\r\n?/', "\n", self::string($section['text'] ?? null));

        if ($code === '') {
            $errors["{$path}.code"] = 'Escreve o código.';
        } else {
            $check = app(PromoCodeValidator::class)->forEveryone($code);

            if (! $check->valid) {
                $message = (string) $check->message;
                // O aviso do codigo pessoal fala da newsletter; num layout nao serve.
                $errors["{$path}.code"] = str_starts_with($path, 'layout.') && preg_match('/newsletter|campanha/i', $message) === 1
                    ? 'Este código é pessoal: só servem códigos públicos.'
                    : $message;
            }
        }

        if (mb_strlen($text) > self::MAX_COUPON_TEXT) {
            $errors["{$path}.text"] = 'O texto do cupão tem no máximo '.self::MAX_COUPON_TEXT.' caracteres.';
        }

        return ['type' => 'coupon', 'code' => $code, 'text' => $text];
    }

    /** Um caminho da loja (`/x`, nunca `//x` nem `/\x`) ou um endereco https. */
    public static function isAllowedUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20]/', $url) === 1 || str_contains($url, '\\')) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return ! str_starts_with($url, '//');
        }

        return str_starts_with(strtolower($url), 'https://')
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? trim(strip_tags($value)) : '';
    }
}
