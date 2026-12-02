<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Newsletter;
use Carbon\CarbonInterface;
use Laravel\Mcp\Response;

/**
 * O que as ferramentas das campanhas partilham: achar a campanha pelo id e
 * mostrar as horas como o backoffice, em hora de Lisboa (`email.timezone`).
 */
trait HandlesCampaigns
{
    protected function findCampaign(mixed $id): ?Newsletter
    {
        $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : Newsletter::query()->find($id);
    }

    protected function unknownCampaign(): Response
    {
        return Response::error('Campanha desconhecida. Usa campaigns_list para ver os ids.');
    }

    /** Uma data guardada (no fuso da aplicacao), em hora de Lisboa. */
    protected function lisbon(?CarbonInterface $at): ?string
    {
        return $at?->toImmutable()->setTimezone((string) config('email.timezone'))->format('Y-m-d H:i');
    }
}
