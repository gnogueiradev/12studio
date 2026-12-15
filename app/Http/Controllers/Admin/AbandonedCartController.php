<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Marketing\ContactKey;
use App\Marketing\Contacts;
use App\Shop\AbandonedCarts;
use App\Shop\AbandonedRow;
use App\Support\LisbonTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A pagina dos carrinhos abandonados: so leitura, em cima de `AbandonedCarts`.
 * O separador e o periodo vem da query string em portugues e qualquer valor
 * que nao sirva cai no valor por omissao, nunca num erro.
 */
class AbandonedCartController extends Controller
{
    public const PER_PAGE = 25;

    /** O separador do URL -> o da regra. */
    private const TABS = [
        'abandonados' => 'abandoned',
        'a-decorrer' => 'running',
        'recuperados' => 'recovered',
    ];

    public function __construct(private readonly Contacts $contacts) {}

    public function index(Request $request): Response
    {
        $slug = $this->string($request, 'separador');
        $slug = $slug !== null && isset(self::TABS[$slug]) ? $slug : 'abandonados';
        $tab = self::TABS[$slug];

        $days = (int) $this->string($request, 'dias');
        $days = in_array($days, AbandonedCarts::PERIODS, true) ? $days : 30;

        $page = $this->string($request, 'page');
        $page = $page !== null && ctype_digit($page) && (int) $page >= 1 && strlen($page) < 7 ? (int) $page : 1;

        $now = CarbonImmutable::now();
        $rows = AbandonedCarts::rows($tab, $days, $now);
        $summary = AbandonedCarts::summary($days, $now);

        $paginator = new LengthAwarePaginator(
            $rows->forPage($page, self::PER_PAGE)->values(),
            $rows->count(),
            self::PER_PAGE,
            $page,
            ['path' => $request->url(), 'query' => array_filter(['separador' => $slug === 'abandonados' ? null : $slug, 'dias' => $days === 30 ? null : $days])],
        );

        // Uma so consulta aos contactos para a pagina toda.
        $known = array_flip($this->contacts->known(
            array_values(array_filter(array_map(fn (AbandonedRow $row): ?string => $row->userId === null ? $row->email : null, $paginator->items()))),
        ));

        $paginator = $paginator->through(fn (AbandonedRow $row): array => $this->present($row, $known));

        return Inertia::render('admin/carrinhos/index', [
            'rows' => $paginator,
            'summary' => $summary,
            'filters' => ['separador' => $slug, 'dias' => $days],
            // Os abandonados e os recuperados vem do resumo (ja calculados);
            // so os "a decorrer" precisam de uma passagem propria.
            'tabCounts' => [
                'abandoned' => $summary['abandonedCount'],
                'running' => AbandonedCarts::rows('running', $days, $now)->count(),
                'recovered' => $summary['recoveredCount'],
            ],
            'checkoutsPrunedNote' => $days === 60,
        ]);
    }

    /**
     * @param  array<string, int>  $known  os emails que sao contactos
     * @return array<string, mixed>
     */
    private function present(AbandonedRow $row, array $known): array
    {
        $recovery = $row->recovery;

        return [
            'key' => $row->source.':'.$row->id,
            'source' => $row->source,
            'id' => $row->id,
            'startedAt' => LisbonTime::format($row->startedAt),
            'email' => $row->email,
            'name' => $row->name,
            'userId' => $row->userId,
            'personHref' => $this->personHref($row, $known),
            'lines' => $row->lines,
            'valueCents' => $row->valueCents,
            'valueIsToday' => $row->valueIsToday,
            'promoCode' => $row->promoCode,
            'multibanco' => $row->multibanco,
            'paymentFailed' => $row->paymentFailed,
            'reminder' => [
                'status' => $row->reminder['status'],
                'at' => LisbonTime::format($row->reminder['at']),
                'reason' => $row->reminder['reason'],
            ],
            'recovery' => $recovery === null ? null : [
                'orderId' => $recovery['orderId'],
                'orderNumber' => $recovery['orderNumber'],
                'at' => LisbonTime::format($recovery['at']),
                'totalCents' => $recovery['totalCents'],
                'pending' => $recovery['pending'],
                'byEmail' => $recovery['byEmail'],
            ],
        ];
    }

    /**
     * A ficha da pessoa, sem o email no URL: a conta pelo id, o contacto pela
     * chave cifrada; sem nenhuma das duas, null.
     *
     * @param  array<string, int>  $known
     */
    private function personHref(AbandonedRow $row, array $known): ?string
    {
        if ($row->userId !== null) {
            return route('admin.clientes.index', ['editar' => $row->userId]);
        }

        if ($row->email !== null && isset($known[$row->email])) {
            return route('admin.marketing.contacts.show', ContactKey::encode($row->email));
        }

        return null;
    }

    /** Um valor da query string que e texto; um array ou nada ficam de fora. */
    private function string(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
