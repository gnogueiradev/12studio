<?php

namespace App\Services;

use App\Support\LocalizedUrl;

/**
 * A montra publica: se esta aberta, e os contactos e redes que mostra aos
 * clientes (rodape, pagina de contacto, botao "Fala connosco").
 *
 * O mesmo esquema do BrandSettings: config por omissao, tabela `settings` por
 * cima assim que o dono grava. O `STORE_OPEN` do .env passa a ser so o valor de
 * arranque — depois de gravado em Definicoes -> Estado da loja, manda a BD,
 * porque a mesma instalacao vai servir mais do que uma loja.
 *
 * As Definicoes editam-no em tres paginas: Estado (aberta, compras), Montra
 * (contactos, idiomas, redes) e Promocoes (faixa de aviso, ofertas).
 */
class StoreSettings
{
    public const KEY_OPEN = 'store.open';

    /** Compras na montra: desligadas, so a equipa (admins) ou ligadas. */
    public const KEY_SHOP = 'store.shop';

    public const SHOP_MODES = ['off', 'staff', 'on'];

    public const KEY_CONTACT_EMAIL = 'store.contact_email';

    public const KEY_PHONE = 'store.phone';

    public const KEY_ADDRESS = 'store.address';

    public const KEY_OPENING_HOURS = 'store.opening_hours';

    public const KEY_RESPONSE_HOURS = 'store.response_hours';

    public const KEY_SOCIAL = 'store.social';

    public const KEY_LOCALES = 'store.locales';

    /** A faixa de aviso no topo da montra: { enabled, text: {pt, es, …}, link }. */
    public const KEY_ANNOUNCEMENT = 'store.announcement';

    /** Uma linha so: no telemovel, mais do que isto ja sao tres. */
    public const ANNOUNCEMENT_MAX = 160;

    /**
     * As ofertas para voltar a comprar (App\Customers\RepeatOffers):
     * { enabled, percent, days_after_shipping, valid_days, reminder_days }.
     */
    public const KEY_OFFERS = 'store.offers';

    /** Desligadas a nascenca: so saem quando o dono as liga. */
    private const OFFERS_DEFAULTS = [
        'enabled' => false,
        'percent' => 10,
        'days_after_shipping' => 21,
        'valid_days' => 45,
        'reminder_days' => 7,
    ];

    /**
     * A entrega em mao em Gaia (App\Shop\HandDelivery):
     * { enabled, postal_codes }. Cada codigo e de 4 digitos (cobre todas as
     * moradas desse prefixo) ou de 7 (so esse).
     */
    public const KEY_HAND_DELIVERY = 'store.hand_delivery';

    /**
     * Codigos de 4 digitos que so servem Vila Nova de Gaia. 4415 e 4430 ficam
     * de fora ate o dono os confirmar nos CTT (so os vimos num agregador de
     * terceiros); 4420, 4425 e 4435 sao de Gondomar/Maia e nunca entram.
     *
     * @var list<string>
     */
    public const HAND_DELIVERY_DEFAULT_POSTAL_CODES = ['4400', '4405', '4410'];

    /**
     * Redes que a montra sabe mostrar => [rotulo, hosts aceites]. O host
     * confere-se ao gravar: um link do TikTok colado no campo do Instagram
     * aparecia no rodape com o icone errado.
     */
    public const SOCIAL_NETWORKS = [
        'instagram' => ['Instagram', ['instagram.com']],
        'tiktok' => ['TikTok', ['tiktok.com']],
        'facebook' => ['Facebook', ['facebook.com', 'fb.com']],
        'pinterest' => ['Pinterest', ['pinterest.com', 'pinterest.pt']],
        'youtube' => ['YouTube', ['youtube.com', 'youtu.be']],
        'etsy' => ['Etsy', ['etsy.com']],
    ];

    public function __construct(
        private SettingService $settings,
    ) {}

    public function isOpen(): bool
    {
        $value = $this->settings->get(self::KEY_OPEN);

        return is_bool($value) ? $value : (bool) config('access.store_open');
    }

    /**
     * Sem nada gravado (ou com um valor que ja nao existe), desligadas: a loja
     * so passa a vender quando o dono o escolhe.
     */
    public function shopMode(): string
    {
        $value = $this->settings->get(self::KEY_SHOP);

        return is_string($value) && in_array($value, self::SHOP_MODES, true) ? $value : 'off';
    }

    /**
     * Os idiomas ligados nesta loja, pela ordem do config/locales.php. O de
     * omissao esta sempre — e o da raiz do site, sem ele nao havia montra.
     * Sem nada gravado, estao todos.
     *
     * @return array<int, string>
     */
    public function locales(): array
    {
        $all = array_keys((array) config('locales.available'));
        $default = (string) config('locales.default');
        $saved = $this->settings->get(self::KEY_LOCALES);

        if (! is_array($saved)) {
            return $all;
        }

        return array_values(array_filter(
            $all,
            fn (string $locale): bool => $locale === $default || in_array($locale, $saved, true),
        ));
    }

    public function hasLocale(string $locale): bool
    {
        return in_array($locale, $this->locales(), true);
    }

    /**
     * Os valores tal como as paginas das Definicoes (Estado, Montra, Promocoes)
     * os editam: todas as redes presentes, vazias quando nao ha link. E tambem
     * o que o UpdateStoreSettingsRequest usa para completar o que uma pagina
     * nao manda.
     *
     * @return array{open: bool, shop: string, contact_email: string, phone: string, address: string, opening_hours: string, response_hours: int|null, social: array<string, string>, locales: array<int, string>, announcement: array{enabled: bool, text: array<string, string>, link: string}, offers: array{enabled: bool, percent: int, days_after_shipping: int, valid_days: int, reminder_days: int}, hand_delivery: array{enabled: bool, postal_codes: list<string>}}
     */
    public function toForm(): array
    {
        $saved = $this->settings->get(self::KEY_SOCIAL);
        $saved = is_array($saved) ? $saved : [];

        $social = [];
        foreach (array_keys(self::SOCIAL_NETWORKS) as $network) {
            $social[$network] = is_string($saved[$network] ?? null) ? $saved[$network] : '';
        }

        $hours = $this->settings->get(self::KEY_RESPONSE_HOURS);

        return [
            'open' => $this->isOpen(),
            'shop' => $this->shopMode(),
            'contact_email' => $this->string(self::KEY_CONTACT_EMAIL),
            'phone' => $this->string(self::KEY_PHONE),
            'address' => $this->string(self::KEY_ADDRESS),
            'opening_hours' => $this->string(self::KEY_OPENING_HOURS),
            'response_hours' => is_int($hours) ? $hours : null,
            'social' => $social,
            'locales' => $this->locales(),
            'announcement' => $this->announcementForm(),
            'offers' => $this->offers(),
            'hand_delivery' => $this->handDelivery(),
        ];
    }

    /**
     * As ofertas como foram gravadas; o que faltar (ou ja nao for um numero
     * inteiro) fica na omissao.
     *
     * @return array{enabled: bool, percent: int, days_after_shipping: int, valid_days: int, reminder_days: int}
     */
    public function offers(): array
    {
        $saved = $this->settings->get(self::KEY_OFFERS);
        $saved = is_array($saved) ? $saved : [];

        $offers = self::OFFERS_DEFAULTS;
        $offers['enabled'] = ($saved['enabled'] ?? false) === true;

        foreach (['percent', 'days_after_shipping', 'valid_days', 'reminder_days'] as $key) {
            if (is_int($saved[$key] ?? null)) {
                $offers[$key] = $saved[$key];
            }
        }

        return $offers;
    }

    /**
     * A entrega em mao como foi gravada: desligada a nascenca, e sem lista
     * gravada valem os codigos por omissao.
     *
     * @return array{enabled: bool, postal_codes: list<string>}
     */
    public function handDelivery(): array
    {
        $saved = $this->settings->get(self::KEY_HAND_DELIVERY);
        $saved = is_array($saved) ? $saved : [];

        $codes = [];
        if (is_array($saved['postal_codes'] ?? null)) {
            foreach ($saved['postal_codes'] as $code) {
                if (is_string($code) && preg_match('/^\d{4}(-\d{3})?$/', $code) === 1) {
                    $codes[] = $code;
                }
            }
        }

        return [
            'enabled' => ($saved['enabled'] ?? false) === true,
            'postal_codes' => $codes !== [] ? array_values(array_unique($codes)) : self::HAND_DELIVERY_DEFAULT_POSTAL_CODES,
        ];
    }

    /**
     * A faixa de aviso como a montra a mostra, no idioma da pagina: o texto
     * desse idioma ou, vazio, o portugues; o link ja com o prefixo do idioma.
     * Desligada ou sem texto, null — e a montra nao mostra faixa nenhuma.
     *
     * @return array{text: string, href: string|null, external: bool}|null
     */
    public function announcement(?string $locale = null): ?array
    {
        $locale ??= app()->getLocale();
        $form = $this->announcementForm();
        $text = $form['text'][$locale] ?? '';

        if ($text === '') {
            $text = $form['text'][(string) config('locales.default')] ?? '';
        }

        if (! $form['enabled'] || $text === '') {
            return null;
        }

        $link = $form['link'];
        $external = str_starts_with($link, 'https://');

        return [
            'text' => $text,
            'href' => match (true) {
                $link === '' => null,
                $external => $link,
                default => LocalizedUrl::path($link, $locale),
            },
            'external' => $external,
        ];
    }

    /**
     * O payload ja validado do UpdateStoreSettingsRequest -> o mapa
     * chave => valor pronto para o SettingService::setMany(). Redes que a
     * montra nao conhece ficam de fora. `shop` e obrigatorio (o pedido
     * valida-o); sem ele nao ha modo para gravar.
     *
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    public function fromForm(array $form): array
    {
        $social = [];
        foreach (array_keys(self::SOCIAL_NETWORKS) as $network) {
            $social[$network] = trim((string) ($form['social'][$network] ?? ''));
        }

        $hours = $form['response_hours'] ?? null;

        $values = [
            self::KEY_OPEN => (bool) $form['open'],
            self::KEY_SHOP => (string) $form['shop'],
            self::KEY_CONTACT_EMAIL => trim((string) ($form['contact_email'] ?? '')),
            self::KEY_PHONE => trim((string) ($form['phone'] ?? '')),
            self::KEY_ADDRESS => trim((string) ($form['address'] ?? '')),
            self::KEY_OPENING_HOURS => trim((string) ($form['opening_hours'] ?? '')),
            self::KEY_RESPONSE_HOURS => $hours === null ? null : (int) $hours,
            self::KEY_SOCIAL => $social,
        ];

        // So quando o formulario os traz: um pedido sem `locales` nao desliga
        // idioma nenhum.
        if (array_key_exists('locales', $form)) {
            $values[self::KEY_LOCALES] = array_values(array_unique([
                (string) config('locales.default'),
                ...array_map('strval', (array) $form['locales']),
            ]));
        }

        // Tambem so quando vem: um pedido sem ela nao apaga a faixa.
        if (is_array($form['announcement'] ?? null)) {
            $announcement = $form['announcement'];

            $text = [];
            foreach (array_keys((array) config('locales.available')) as $locale) {
                $text[$locale] = trim((string) ($announcement['text'][$locale] ?? ''));
            }

            $values[self::KEY_ANNOUNCEMENT] = [
                'enabled' => (bool) ($announcement['enabled'] ?? false),
                'text' => $text,
                'link' => trim((string) ($announcement['link'] ?? '')),
            ];
        }

        // As ofertas, igual: so quando vem o grupo.
        if (is_array($form['offers'] ?? null)) {
            $offers = $form['offers'];

            $values[self::KEY_OFFERS] = [
                'enabled' => (bool) ($offers['enabled'] ?? false),
                'percent' => (int) ($offers['percent'] ?? self::OFFERS_DEFAULTS['percent']),
                'days_after_shipping' => (int) ($offers['days_after_shipping'] ?? self::OFFERS_DEFAULTS['days_after_shipping']),
                'valid_days' => (int) ($offers['valid_days'] ?? self::OFFERS_DEFAULTS['valid_days']),
                'reminder_days' => (int) ($offers['reminder_days'] ?? self::OFFERS_DEFAULTS['reminder_days']),
            ];
        }

        // A entrega em mao, igual: so quando vem o grupo. Repetidos juntam-se.
        if (is_array($form['hand_delivery'] ?? null)) {
            $hand = $form['hand_delivery'];

            $codes = [];
            foreach ((array) ($hand['postal_codes'] ?? []) as $code) {
                $codes[] = trim((string) $code);
            }

            $values[self::KEY_HAND_DELIVERY] = [
                'enabled' => (bool) ($hand['enabled'] ?? false),
                'postal_codes' => array_values(array_unique(array_filter($codes, fn (string $code): bool => $code !== ''))),
            ];
        }

        return $values;
    }

    /**
     * As redes como opcoes para o formulario: { value, label }, a forma do
     * `Option` do frontend (resources/js/lib/options.ts).
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function networkOptions(): array
    {
        return collect(self::SOCIAL_NETWORKS)
            ->map(fn (array $network, string $key): array => ['value' => $key, 'label' => $network[0]])
            ->values()
            ->all();
    }

    /**
     * Os idiomas como opcoes para o formulario, com o de omissao marcado (nao
     * se pode desligar).
     *
     * @return array<int, array{value: string, label: string, locked: bool}>
     */
    public function localeOptions(): array
    {
        $default = (string) config('locales.default');

        return collect((array) config('locales.available'))
            ->map(fn (array $locale, string $code): array => [
                'value' => $code,
                'label' => (string) $locale['name'],
                'locked' => $code === $default,
            ])
            ->values()
            ->all();
    }

    /**
     * A faixa como foi gravada, com todos os idiomas presentes (vazios quando
     * nao ha texto). Sem nada gravado, desligada.
     *
     * @return array{enabled: bool, text: array<string, string>, link: string}
     */
    private function announcementForm(): array
    {
        $saved = $this->settings->get(self::KEY_ANNOUNCEMENT);
        $saved = is_array($saved) ? $saved : [];
        $savedText = is_array($saved['text'] ?? null) ? $saved['text'] : [];

        $text = [];
        foreach (array_keys((array) config('locales.available')) as $locale) {
            $text[$locale] = is_string($savedText[$locale] ?? null) ? $savedText[$locale] : '';
        }

        return [
            'enabled' => ($saved['enabled'] ?? false) === true,
            'text' => $text,
            'link' => is_string($saved['link'] ?? null) ? $saved['link'] : '',
        ];
    }

    private function string(string $key): string
    {
        $value = $this->settings->get($key);

        return is_string($value) ? $value : '';
    }
}
