<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Support\Contrast;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * O aspeto dos emails que a loja manda: as cores, a letra, os cantos, o topo
 * (logotipo ou nome) e uma linha extra no rodape. O texto de cada email e dos
 * templates (App\Email\Templates); isto e so a roupa, igual para todos.
 *
 * Os valores de origem sao os do tema `default` do Laravel, que os emails
 * usavam ate aqui: sem nada gravado (ou com eles gravados), o HTML sai igual,
 * byte a byte (os instantaneos dos testes conferem-no).
 *
 * O tema (resources/views/mail/studio.blade.php) e as seccoes dos emails
 * (App\Email\Sections\SectionRenderer) leem daqui. Nada do que se grava chega
 * la como texto livre: as cores so #rrggbb, a letra e os cantos so chaves de
 * listas fechadas (a pilha CSS e o px saem daqui), e a linha do rodape sai
 * escapada, como texto simples.
 *
 * Gravar leva a versao lida (compare-and-set, como os templates): outra aba
 * ou o MCP gravou entretanto, recusa e nada muda.
 *
 * @phpstan-type Appearance array{background: string, card: string, text: string, heading: string, link: string, button: string, button_text: string, muted: string, border: string, font: string, radius: string, header: string, footer_text: string}
 */
class EmailAppearance
{
    public const KEY = 'email_appearance';

    /** Os valores do tema `default` do Laravel (o aspeto de sempre). */
    public const DEFAULT_COLORS = [
        'background' => '#fafafa',
        'card' => '#ffffff',
        'text' => '#52525b',
        'heading' => '#18181b',
        'link' => '#18181b',
        'button' => '#18181b',
        'button_text' => '#ffffff',
        'muted' => '#a1a1aa',
        'border' => '#e4e4e7',
    ];

    /** Cor => [rotulo, ajuda], para o backoffice e o MCP. */
    public const COLOR_LABELS = [
        'background' => ['Fundo', 'À volta do cartão do email.'],
        'card' => ['Cartão', 'O fundo do corpo do email.'],
        'text' => ['Texto', 'O texto corrido, os preços e as caixas.'],
        'heading' => ['Títulos', 'Os títulos, o nome da loja no topo e o código dos cupões.'],
        'link' => ['Links', 'Os links no texto e o nome das peças.'],
        'button' => ['Botões e destaques', 'O fundo dos botões, a barra das caixas e a moldura dos cupões.'],
        'button_text' => ['Texto dos botões', 'O texto por cima da cor dos botões.'],
        'muted' => ['Texto secundário', 'O rodapé.'],
        'border' => ['Linhas', 'As linhas divisórias e a borda do cartão.'],
    ];

    /**
     * As letras: chave => [rotulo, pilha CSS]. So letras que ja estao no
     * computador ou no telemovel de quem le: um email nao carrega letras de
     * fora em quase nenhum programa. As pilhas so tem aspas simples (vao parar
     * a um atributo style="...").
     */
    public const FONTS = [
        'system' => ['A do sistema', "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif, 'Apple Color Emoji', 'Segoe UI Emoji', 'Segoe UI Symbol'"],
        'helvetica' => ['Helvetica / Arial', "'Helvetica Neue', Helvetica, Arial, sans-serif"],
        'verdana' => ['Verdana', 'Verdana, Geneva, Tahoma, sans-serif'],
        'trebuchet' => ['Trebuchet', "'Trebuchet MS', 'Lucida Grande', 'Lucida Sans Unicode', Tahoma, sans-serif"],
        'georgia' => ['Georgia', "Georgia, 'Times New Roman', Times, serif"],
        'palatino' => ['Palatino', "'Palatino Linotype', Palatino, 'Book Antiqua', Georgia, serif"],
    ];

    public const DEFAULT_FONT = 'system';

    /**
     * Os cantos, em px: o cartao, os botoes do Markdown, as imagens e os
     * botoes das seccoes, e a moldura do cupao. O `small` e o de sempre
     * (4, 4, 6 e 8).
     */
    public const RADII = [
        'square' => ['card' => 0, 'button' => 0, 'section' => 0, 'coupon' => 0],
        'small' => ['card' => 4, 'button' => 4, 'section' => 6, 'coupon' => 8],
        'medium' => ['card' => 8, 'button' => 8, 'section' => 8, 'coupon' => 12],
        'round' => ['card' => 16, 'button' => 24, 'section' => 12, 'coupon' => 16],
    ];

    public const RADIUS_LABELS = [
        'square' => 'Retos',
        'small' => 'Pouco arredondados',
        'medium' => 'Arredondados',
        'round' => 'Muito arredondados',
    ];

    public const DEFAULT_RADIUS = 'small';

    /** O topo: o logotipo do tema (o nome, se nao houver) ou sempre o nome. */
    public const HEADERS = [
        'logo' => 'O logotipo (o nome da loja, se não houver logotipo)',
        'name' => 'O nome da loja',
    ];

    public const DEFAULT_HEADER = 'logo';

    /** A linha extra do rodape: texto simples, ate 300 caracteres e 3 linhas. */
    public const FOOTER_MAX = 300;

    public const FOOTER_MAX_LINES = 3;

    public const STALE_MESSAGE = 'Alguém gravou o aspeto dos emails entretanto. Recarrega e volta a tentar.';

    /**
     * O aspeto que uma pre-visualizacao esta a experimentar, por gravar.
     *
     * @var Appearance|null
     */
    private ?array $trying = null;

    public function __construct(
        private SettingService $settings,
    ) {}

    /**
     * Os valores de origem, todos.
     *
     * @return Appearance
     */
    public static function defaults(): array
    {
        return self::DEFAULT_COLORS + [
            'font' => self::DEFAULT_FONT,
            'radius' => self::DEFAULT_RADIUS,
            'header' => self::DEFAULT_HEADER,
            'footer_text' => '',
        ];
    }

    /**
     * O aspeto em vigor: o que uma pre-visualizacao experimenta, senao o
     * gravado por cima dos valores de origem. Um valor gravado que nao passe
     * nas regras (mexido a mao na BD) e ignorado: vale o de origem.
     *
     * @return Appearance
     */
    public function values(): array
    {
        return $this->trying ?? self::normalize($this->stored()['values']);
    }

    /** A versao gravada (0 se nunca se gravou). */
    public function version(): int
    {
        return $this->stored()['version'];
    }

    /**
     * Quem gravou por ultimo e quando, para o backoffice.
     *
     * @return array{at: string|null, by: string|null}
     */
    public function lastChange(): array
    {
        $stored = $this->stored();
        $name = $stored['updated_by'] === null ? null : User::query()->whereKey($stored['updated_by'])->value('name');

        return ['at' => $stored['updated_at'], 'by' => is_string($name) ? $name : null];
    }

    public function isCustom(): bool
    {
        return $this->values() !== self::defaults();
    }

    /**
     * Corre `$render` com outro aspeto (ja validado), sem gravar nada: a
     * pre-visualizacao do backoffice e do MCP. O aspeto em vigor volta no fim,
     * mesmo com um erro a meio.
     *
     * @template T
     *
     * @param  Appearance  $appearance
     * @param  Closure(): T  $render
     * @return T
     */
    public function trying(array $appearance, Closure $render): mixed
    {
        $before = $this->trying;
        $this->trying = self::normalize($appearance);

        try {
            return $render();
        } finally {
            $this->trying = $before;
        }
    }

    /**
     * Valida um aspeto completo (o backoffice) ou so os campos a mudar, por
     * cima do gravado (`$partial`, o MCP). Devolve-o limpo e completo: hex em
     * minusculas, o rodape sem espacos a mais. Sem `$checkContrast` (so a
     * pre-visualizacao do backoffice: e ao experimentar que se ve que nao se
     * le), o contraste nao se confere; o resto das regras sim, sempre.
     *
     * @param  array<string, mixed>  $input
     * @return Appearance
     *
     * @throws ValidationException
     */
    public function validate(array $input, bool $partial = false, bool $checkContrast = true): array
    {
        $unknown = array_diff(array_keys($input), array_keys(self::defaults()));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'appearance' => 'Campos que o aspeto não tem: '.implode(', ', $unknown).'. Os campos são: '.implode(', ', array_keys(self::defaults())).'.',
            ]);
        }

        $required = $partial ? 'sometimes' : 'required';
        $rules = [
            'font' => [$required, 'string', Rule::in(array_keys(self::FONTS))],
            'radius' => [$required, 'string', Rule::in(array_keys(self::RADII))],
            'header' => [$required, 'string', Rule::in(array_keys(self::HEADERS))],
            // Texto simples: sem caracteres de controlo (as mudancas de linha
            // passam) e sem < ou > (sai escapado, mas nem chega a parecer HTML).
            'footer_text' => ['nullable', 'string', 'max:'.self::FOOTER_MAX, 'regex:/\A[^\x00-\x09\x0B\x0C\x0E-\x1F\x7F<>]*\z/u'],
        ];
        $messages = [
            'font.in' => 'Letra desconhecida. As letras: '.implode(', ', array_keys(self::FONTS)).'.',
            'radius.in' => 'Cantos desconhecidos. As opções: '.implode(', ', array_keys(self::RADII)).'.',
            'header.in' => 'Topo desconhecido. As opções: '.implode(', ', array_keys(self::HEADERS)).'.',
            'footer_text.regex' => 'A linha do rodapé é texto simples: sem < nem > nem caracteres de controlo.',
            'footer_text.max' => 'A linha do rodapé tem no máximo '.self::FOOTER_MAX.' caracteres.',
        ];
        $attributes = ['font' => 'letra', 'radius' => 'cantos', 'header' => 'topo', 'footer_text' => 'linha do rodapé'];

        foreach (self::DEFAULT_COLORS as $color => $default) {
            // `\z` e nao `$`: o `$` deixava passar um "\n" no fim.
            $rules[$color] = [$required, 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
            $messages["{$color}.regex"] = 'A cor ":attribute" tem de ser um código #rrggbb (ex. #18181b).';
            $attributes[$color] = mb_strtolower(self::COLOR_LABELS[$color][0]);
        }

        $data = Validator::make($input, $rules, $messages, $attributes)->validate();

        $merged = [...($partial ? $this->stored()['values'] : []), ...$data];
        $clean = self::normalize($merged);
        $clean['footer_text'] = self::cleanFooter($data['footer_text'] ?? ($partial ? $clean['footer_text'] : ''));

        if (substr_count($clean['footer_text'], "\n") >= self::FOOTER_MAX_LINES) {
            throw ValidationException::withMessages(['footer_text' => 'A linha do rodapé tem no máximo '.self::FOOTER_MAX_LINES.' linhas.']);
        }

        if ($checkContrast) {
            $this->checkContrast($clean);
        }

        return $clean;
    }

    /**
     * Grava um aspeto ja validado, se a versao lida ainda for a gravada.
     * Devolve a versao nova.
     *
     * @param  Appearance  $appearance
     *
     * @throws StaleEmailAppearanceException
     */
    public function save(array $appearance, int $expectedVersion, ?User $user): int
    {
        return DB::transaction(function () use ($appearance, $expectedVersion, $user): int {
            $row = Setting::query()->whereKey(self::KEY)->lockForUpdate()->first();
            $current = is_array($row?->value) ? (int) ($row->value['version'] ?? 0) : 0;

            if ($current !== $expectedVersion) {
                throw new StaleEmailAppearanceException;
            }

            $version = $current + 1;

            $this->settings->set(self::KEY, [
                'version' => $version,
                'values' => self::normalize($appearance),
                'updated_at' => now()->format('Y-m-d H:i'),
                'updated_by' => $user?->getKey(),
            ]);

            return $version;
        });
    }

    /**
     * As variaveis do tema (resources/views/mail/studio.blade.php): so hex,
     * pilhas da lista e numeros.
     *
     * @return array<string, mixed>
     */
    public function themeTokens(): array
    {
        $values = $this->values();
        $radius = self::RADII[$values['radius']];

        return [
            ...array_intersect_key($values, self::DEFAULT_COLORS),
            // O tema `default` escreve "#fff" no texto dos botoes; com a cor de
            // origem sai igual, para o HTML de sempre nao mudar.
            'button_text_css' => $values['button_text'] === '#ffffff' ? '#fff' : $values['button_text'],
            'font_stack' => self::FONTS[$values['font']][1],
            'radius_card' => $radius['card'].'px',
            'radius_button' => $radius['button'].'px',
            // O h2 e o h3 nao tinham cor (herdavam a do texto): so a ganham
            // quando a cor dos titulos muda, e o HTML de origem fica igual.
            'color_subheadings' => $values['heading'] !== self::DEFAULT_COLORS['heading'],
            // A caixa (a referencia Multibanco) fica dentro do cartao, com o
            // texto do cartao, mas pintava-se com o fundo de fora: com um fundo
            // escuro o texto deixava de se ler. Fica com o fundo de fora quando
            // o texto se le sobre ele (o de origem, e o HTML nao muda); senao,
            // com a cor das linhas e, em ultimo caso, com a do cartao.
            'panel_background' => $this->panelBackground($values),
            // O nome da loja no topo fica fora do cartao, sobre o fundo: com
            // a cor dos titulos num fundo escuro desaparecia.
            'header_name' => Contrast::ratio($values['heading'], $values['background']) >= Contrast::AA_LARGE
                ? $values['heading']
                : $values['card'],
        ];
    }

    /**
     * O fundo da caixa: o primeiro de fundo, linhas e cartao em que o texto
     * se le como texto corrido.
     *
     * @param  array<string, mixed>  $values
     */
    private function panelBackground(array $values): string
    {
        foreach (['background', 'border'] as $candidate) {
            if (Contrast::ratio($values['text'], $values[$candidate]) >= Contrast::AA_TEXT) {
                return $values[$candidate];
            }
        }

        return $values['card'];
    }

    /** Uma cor do aspeto em vigor (#rrggbb), para as seccoes. */
    public function color(string $name): string
    {
        return $this->values()[$name] ?? self::DEFAULT_COLORS[$name];
    }

    /** Um canto do aspeto em vigor, em px: card, button, section ou coupon. */
    public function radius(string $part): int
    {
        return self::RADII[$this->values()['radius']][$part];
    }

    /** O topo mostra o logotipo (quando ha)? */
    public function showsLogo(): bool
    {
        return $this->values()['header'] === 'logo';
    }

    /**
     * A linha extra do rodape em HTML (um <p> numa linha so, que o CommonMark
     * deixa como esta), ou '' sem nenhuma. O texto vai escapado e as linhas
     * viram <br>: nunca HTML nem Markdown de quem o escreveu.
     */
    public function footerHtml(): string
    {
        $text = $this->values()['footer_text'];

        if ($text === '') {
            return '';
        }

        return '<p>'.implode('<br>', array_map(fn (string $line): string => e($line), explode("\n", $text))).'</p>';
    }

    /**
     * Para o backoffice e o MCP: as opcoes das listas.
     *
     * @return array{colors: list<array{value: string, label: string, help: string}>, fonts: list<array{value: string, label: string}>, radii: list<array{value: string, label: string}>, headers: list<array{value: string, label: string}>, footer_max: int, footer_max_lines: int}
     */
    public static function options(): array
    {
        return [
            'colors' => array_map(
                fn (string $key): array => ['value' => $key, 'label' => self::COLOR_LABELS[$key][0], 'help' => self::COLOR_LABELS[$key][1]],
                array_keys(self::DEFAULT_COLORS),
            ),
            'fonts' => array_map(
                fn (string $key): array => ['value' => $key, 'label' => self::FONTS[$key][0]],
                array_keys(self::FONTS),
            ),
            'radii' => array_map(
                fn (string $key): array => ['value' => $key, 'label' => self::RADIUS_LABELS[$key]],
                array_keys(self::RADII),
            ),
            'headers' => array_map(
                fn (string $key): array => ['value' => $key, 'label' => self::HEADERS[$key]],
                array_keys(self::HEADERS),
            ),
            'footer_max' => self::FOOTER_MAX,
            'footer_max_lines' => self::FOOTER_MAX_LINES,
        ];
    }

    /**
     * Um aspeto qualquer, completo e so com valores das regras: o que nao
     * passa volta ao de origem. E a ultima porta antes do CSS.
     *
     * @param  array<string, mixed>  $values
     * @return Appearance
     */
    public static function normalize(array $values): array
    {
        $clean = [];

        foreach (self::DEFAULT_COLORS as $color => $default) {
            $value = $values[$color] ?? null;
            $clean[$color] = self::isHex($value) ? strtolower($value) : $default;
        }

        $font = $values['font'] ?? null;
        $clean['font'] = is_string($font) && array_key_exists($font, self::FONTS) ? $font : self::DEFAULT_FONT;

        $radius = $values['radius'] ?? null;
        $clean['radius'] = is_string($radius) && array_key_exists($radius, self::RADII) ? $radius : self::DEFAULT_RADIUS;

        $header = $values['header'] ?? null;
        $clean['header'] = is_string($header) && array_key_exists($header, self::HEADERS) ? $header : self::DEFAULT_HEADER;

        $footer = $values['footer_text'] ?? null;
        $clean['footer_text'] = is_string($footer)
            && mb_strlen($footer) <= self::FOOTER_MAX
            && preg_match('/\A[^\x00-\x09\x0B\x0C\x0E-\x1F\x7F<>]*\z/u', $footer) === 1
                ? self::cleanFooter($footer)
                : '';

        return $clean;
    }

    public static function isHex(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $value) === 1;
    }

    /** O rodape: \r\n -> \n, sem espacos nas pontas nem linhas em branco. */
    private static function cleanFooter(mixed $text): string
    {
        if (! is_string($text)) {
            return '';
        }

        $lines = array_map('trim', explode("\n", str_replace(["\r\n", "\r"], "\n", $text)));

        return implode("\n", array_values(array_filter($lines, fn (string $line): bool => $line !== '')));
    }

    /**
     * O texto, os titulos e os links sobre o cartao, e o texto dos botoes
     * sobre a cor deles, tem de chegar a 3:1 (o minimo da WCAG para texto
     * grande, como no tema da montra). Abaixo disso o email deixava de se ler.
     *
     * @param  Appearance  $appearance
     *
     * @throws ValidationException
     */
    private function checkContrast(array $appearance): void
    {
        $pairs = [
            'text' => ['card', 'O texto e o cartão quase não se distinguem (contraste abaixo de 3:1).'],
            'heading' => ['card', 'Os títulos e o cartão quase não se distinguem (contraste abaixo de 3:1).'],
            'link' => ['card', 'Os links e o cartão quase não se distinguem (contraste abaixo de 3:1).'],
            'button_text' => ['button', 'O texto dos botões e a cor dos botões quase não se distinguem (contraste abaixo de 3:1).'],
        ];
        $errors = [];

        foreach ($pairs as $color => [$against, $message]) {
            if (Contrast::ratio($appearance[$color], $appearance[$against]) < Contrast::AA_LARGE) {
                $errors[$color] = $message;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * O que esta gravado, ja com a forma certa.
     *
     * @return array{version: int, values: array<string, mixed>, updated_at: string|null, updated_by: int|null}
     */
    private function stored(): array
    {
        $saved = $this->settings->get(self::KEY);
        $saved = is_array($saved) ? $saved : [];

        return [
            'version' => is_int($saved['version'] ?? null) ? $saved['version'] : 0,
            'values' => is_array($saved['values'] ?? null) ? $saved['values'] : [],
            'updated_at' => is_string($saved['updated_at'] ?? null) ? $saved['updated_at'] : null,
            'updated_by' => is_int($saved['updated_by'] ?? null) ? $saved['updated_by'] : null,
        ];
    }
}
