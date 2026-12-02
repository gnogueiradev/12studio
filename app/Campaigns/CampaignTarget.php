<?php

namespace App\Campaigns;

use App\Models\Newsletter;
use Illuminate\Validation\ValidationException;

/**
 * O tipo e o segmento de uma campanha a partir do que vem de um pedido (o
 * formulario do editor ou a contagem do painel de envio), com a campanha
 * gravada como recurso. Um so sitio para as duas: se divergissem, a frase
 * descrevia um publico diferente do que se grava e sai.
 *
 * - `type` em falta ou nulo: o gravado (numa nova, a newsletter).
 * - `segment` em falta: o gravado, se o tipo nao mudou; senao o primeiro do
 *   tipo. Nulo: o primeiro do tipo.
 */
final class CampaignTarget
{
    public const UNKNOWN_TYPE = 'Escolhe um tipo de campanha que exista.';

    /**
     * @param  array<array-key, mixed>  $input  com `type` e `segment`, se vierem
     * @return array{type: string, segment: array{key: string, category_id?: int}}
     *
     * @throws ValidationException em `type`, `segment.key` ou `segment.category_id`
     */
    public static function resolve(?Newsletter $saved, array $input): array
    {
        $savedType = $saved?->campaignType() ?? CampaignType::NEWSLETTER;
        $type = $input['type'] ?? null;

        if ($type === null) {
            $type = $savedType;
        } elseif (! is_string($type) || ! in_array($type, CampaignType::ALL, true)) {
            throw ValidationException::withMessages(['type' => self::UNKNOWN_TYPE]);
        }

        $segment = array_key_exists('segment', $input)
            ? $input['segment']
            : ($type === $savedType ? $saved?->segment : null);

        if ($segment !== null && ! is_array($segment)) {
            throw ValidationException::withMessages(['segment.key' => CampaignSegment::UNKNOWN_SEGMENT]);
        }

        return ['type' => $type, 'segment' => CampaignSegment::clean($type, $segment)];
    }
}
