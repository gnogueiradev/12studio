<?php

namespace App\Campaigns;

use App\Models\Category;
use Illuminate\Validation\ValidationException;

/**
 * Os segmentos prontos de uma campanha. Um segmento guarda-se como
 * `{key, category_id?}` em `newsletters.segment`; as regras de cada um vivem
 * no `CampaignAudience`. Os que cada tipo aceita estao no `CampaignType`.
 */
final class CampaignSegment
{
    /** Toda a populacao do tipo. */
    public const ALL = 'all';

    /** Inscritos sem nenhuma compra valida. */
    public const NEVER_BOUGHT = 'never_bought';

    /** Quem comprou um produto de uma categoria (`category_id`). */
    public const CATEGORY = 'category';

    /** Quem comprou, mas a ultima compra foi ha mais de `INACTIVE_DAYS` dias. */
    public const INACTIVE_90 = 'inactive_90';

    /** O aviso de servico: quem tem uma encomenda paga ainda por enviar. */
    public const OPEN_ORDERS = 'open_orders';

    /** O segmento livre: condicoes combinadas, dentro da populacao do tipo (`CustomSegment`). */
    public const CUSTOM = 'custom';

    public const INACTIVE_DAYS = 90;

    public const UNKNOWN_SEGMENT = 'Escolhe um segmento deste tipo de campanha.';

    public const UNKNOWN_CATEGORY = 'Escolhe uma categoria que exista.';

    /**
     * O segmento limpo para este tipo. Null e o primeiro segmento do tipo; uma
     * chave que o tipo nao aceita da erro em `segment.key`; `category` exige o
     * `category_id` de uma categoria que existe (erro em
     * `segment.category_id`). So fica o que a chave usa. `custom` (so nos
     * tipos que o aceitam, `CampaignType::allowsCustom`) vai para o
     * `CustomSegment`, que valida as condicoes.
     *
     * @param  array<array-key, mixed>|null  $segment
     * @return array{key: string, category_id?: int}|array{key: string, match: string, rules: list<array{field: string, op?: string, value: int|bool|string}>}
     *
     * @throws ValidationException
     */
    public static function clean(string $type, ?array $segment): array
    {
        $allowed = CampaignType::segments($type);

        if ($segment === null) {
            return ['key' => $allowed[0]];
        }

        $key = $segment['key'] ?? null;

        if ($key === self::CUSTOM && CampaignType::allowsCustom($type)) {
            return CustomSegment::clean($type, $segment);
        }

        if (! is_string($key) || ! in_array($key, $allowed, true)) {
            throw ValidationException::withMessages(['segment.key' => self::UNKNOWN_SEGMENT]);
        }

        if ($key !== self::CATEGORY) {
            return ['key' => $key];
        }

        // Um inteiro, ou os digitos de um formulario; um true nao e a categoria 1.
        $raw = $segment['category_id'] ?? null;
        $categoryId = is_int($raw) || is_string($raw)
            ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($categoryId === false || ! Category::query()->whereKey($categoryId)->exists()) {
            throw ValidationException::withMessages(['segment.category_id' => self::UNKNOWN_CATEGORY]);
        }

        return ['key' => $key, 'category_id' => $categoryId];
    }
}
