<?php

namespace App\Mcp\Tools\Read;

use App\Marketing\SeasonalCalendar;
use App\Mcp\McpFormat;
use App\Mcp\Tools\StudioTool;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * As proximas datas sazonais, as mesmas do cartao "Proximas datas" do painel
 * de Marketing. Nao ha dados de pessoas.
 */
#[Name('marketing_calendar')]
#[Title('Calendário de datas sazonais')]
#[Description('As próximas datas sazonais para preparar campanhas (Dia da Mãe, Natal, Black Friday, etc.) e as datas que o dono acrescentou, as mesmas do cartão "Próximas datas" do painel de Marketing. Por omissão os próximos 90 dias a contar de hoje (dia de Lisboa); "from" (AAAA-MM-DD) e "days" (0 a 365) são opcionais. Cada data traz a chave, o nome, a data, os dias que faltam, os dias de antecedência sugeridos, "prepare_by" (até quando convém preparar a campanha; "prepare_expired" diz se esse prazo já passou) e um assunto sugerido. Os dias que faltam e "prepare_expired" contam-se sempre a partir de hoje, mesmo com "from" no futuro. Numa janela longa a mesma "key" pode repetir-se (uma entrada por ano). As datas que o dono escondeu não aparecem. Só leitura: as datas gerem-se no backoffice.')]
#[IsReadOnly]
#[IsIdempotent]
class MarketingCalendarTool extends StudioTool
{
    public function __construct(private SeasonalCalendar $calendar) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('O dia de partida, AAAA-MM-DD. Por omissão, hoje (Lisboa).'),
            'days' => $schema->integer()->min(0)->max(SeasonalCalendar::MAX_DAYS)
                ->description('Quantos dias olhar para a frente (por omissão '.SeasonalCalendar::DEFAULT_DAYS.', máximo '.SeasonalCalendar::MAX_DAYS.').'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'min:0', 'max:'.SeasonalCalendar::MAX_DAYS],
        ]);

        $from = isset($data['from'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', $data['from'], 'UTC')
            : $this->calendar->today();
        $days = (int) ($data['days'] ?? SeasonalCalendar::DEFAULT_DAYS);

        return Response::structured([
            'from' => $from->toDateString(),
            'days' => $days,
            'dates' => array_map(function (array $row): array {
                // O nome e o assunto das datas do dono sao texto livre; os do
                // catalogo sao nossos.
                if ($row['source'] === 'own') {
                    $row['name'] = McpFormat::untrusted($row['name']);
                    $row['subject'] = McpFormat::untrusted($row['subject']);
                }

                return $row;
            }, $this->calendar->upcoming($from, $days)),
        ]);
    }
}
