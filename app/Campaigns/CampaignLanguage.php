<?php

namespace App\Campaigns;

use App\Email\Locale\MailLocale;
use App\Models\Newsletter;
use App\Services\StoreSettings;
use Illuminate\Validation\ValidationException;

/**
 * A lingua de uma campanha (`newsletters.locale`), escolha explicita do dono:
 *
 * - nula: vai a todos, em portugues (o de sempre);
 * - preenchida: so a quem tem essa lingua (`MailLocale::pick` da lingua
 *   guardada; `pt` apanha tambem quem nao tem), e sai toda nela.
 *
 * So se grava uma lingua que a loja tem ligada. Nao depende do interruptor
 * dos emails noutras linguas.
 */
final class CampaignLanguage
{
    public const UNKNOWN = 'Escolhe uma língua que a loja tenha ligada.';

    /** Como cada lingua se diz na frase ("em inglês") e nas opcoes do editor. */
    private const NAMES = [
        'pt' => 'português',
        'es' => 'espanhol',
        'en' => 'inglês',
        'fr' => 'francês',
    ];

    /** A lingua da campanha, ou null (todos, em portugues). */
    public static function of(Newsletter $campaign): ?string
    {
        return self::clean($campaign->locale);
    }

    /**
     * A lingua com que a campanha se desenha: a gravada se a loja ainda a
     * tiver ligada, senao null (a de omissao). Uma lingua que a loja
     * desligou entretanto nao pode dar links com o seu prefixo: a montra nao
     * tem essas paginas (404).
     */
    public static function renderable(Newsletter $campaign): ?string
    {
        return self::offered(self::of($campaign));
    }

    /** `$locale` se a loja a tiver ligada, senao null. */
    public static function offered(?string $locale): ?string
    {
        return $locale !== null && MailLocale::isOffered($locale) ? $locale : null;
    }

    /** Um valor gravado ou vindo de um pedido: vazio e null. */
    public static function clean(mixed $locale): ?string
    {
        return is_string($locale) && trim($locale) !== '' ? trim($locale) : null;
    }

    /**
     * Uma lingua pedida: null (ou vazia) quer dizer "todas, em portugues";
     * senao tem de ser uma que a loja tenha ligada.
     *
     * @throws ValidationException em `locale`
     */
    public static function resolve(mixed $value): ?string
    {
        $locale = self::clean($value);

        if ($value !== null && ! is_string($value)) {
            throw ValidationException::withMessages(['locale' => self::UNKNOWN]);
        }

        if ($locale !== null && (! MailLocale::isKnown($locale) || ! app(StoreSettings::class)->hasLocale($locale))) {
            throw ValidationException::withMessages(['locale' => self::UNKNOWN]);
        }

        return $locale;
    }

    /** O nome da lingua em portugues, com maiuscula ("Inglês"). */
    public static function name(string $locale): string
    {
        return ucfirst(self::NAMES[$locale] ?? $locale);
    }

    /** "em inglês": para a frase dos destinatarios; null sem lingua. */
    public static function phrase(?string $locale): ?string
    {
        $locale = self::clean($locale);

        return $locale === null ? null : 'em '.(self::NAMES[$locale] ?? $locale);
    }

    /**
     * As opcoes do campo "Língua": todas, em portugues, e uma por cada lingua
     * que a loja tem ligada. Uma campanha com uma lingua que a loja ja nao tem
     * (`$saved`) mostra-a no fim, desativada e com o aviso, para o campo nao
     * ficar em branco.
     *
     * @return list<array{value: string|null, label: string, disabled?: true}>
     */
    public static function options(?string $saved = null): array
    {
        $options = [['value' => null, 'label' => 'Todas, em português']];

        foreach (app(StoreSettings::class)->locales() as $locale) {
            $options[] = ['value' => $locale, 'label' => self::name($locale)];
        }

        $saved = self::clean($saved);

        if ($saved !== null && ! MailLocale::isOffered($saved)) {
            $options[] = ['value' => $saved, 'label' => self::name($saved).' (desligado na loja)', 'disabled' => true];
        }

        return $options;
    }
}
