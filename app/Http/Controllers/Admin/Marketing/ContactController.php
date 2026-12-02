<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Marketing\Attribution;
use App\Marketing\ContactKey;
use App\Marketing\ContactPrivacy;
use App\Marketing\ContactRow;
use App\Marketing\Contacts;
use App\Models\ContactNote;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Support\ShortDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Os contactos no backoffice: a lista (`App\Marketing\Contacts`) e a ficha de
 * cada um. A ficha abre por uma `ContactKey`, nunca pelo email no URL.
 */
class ContactController extends Controller
{
    public const PER_PAGE = 25;

    public function __construct(
        private readonly Contacts $contacts,
        private readonly ContactPrivacy $privacy,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $this->filters($request);

        // So os filtros com valor: o `Contacts::list` recusa (com excecao) um
        // null, e `''` quer dizer "sem filtro".
        $active = array_map(
            fn (string $value): bool => $value === '1',
            array_filter(
                array_intersect_key($filters, array_flip(Contacts::FILTERS)),
                fn (string $value): bool => $value !== '',
            ),
        );

        $contacts = $this->contacts
            ->list($filters['q'], max(1, $request->integer('page', 1)), self::PER_PAGE, $active)
            ->withQueryString()
            ->through(fn (ContactRow $row): array => $this->row($row));

        return Inertia::render('admin/contactos/index', [
            'contacts' => $contacts,
            'filters' => $filters,
        ]);
    }

    public function show(Request $request, string $key): Response
    {
        $profile = $this->contacts->find(ContactKey::decode($key));

        abort_if($profile === null, 404);

        $user = $profile->user;
        $subscription = $profile->subscription;

        return Inertia::render('admin/contactos/show', [
            'contact' => [
                ...$this->row($profile->row),
                // A chave do URL, para as notas voltarem a esta mesma ficha.
                'key' => $key,
                // A lingua guardada (a da inscricao, senao a da conta), ou null.
                'locale' => $profile->locale(),
                'account' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'createdAt' => $user->created_at?->format('Y-m-d'),
                ],
            ],
            'subscription' => $subscription === null ? null : [
                'status' => $subscription->status,
                'source' => $subscription->source,
                'consentVersion' => $subscription->consent_version,
                // Os temas que aceitou (os de uma v1: o resumo mensal).
                'topics' => $subscription->topicList(),
                'confirmedAt' => $subscription->confirmed_at?->format('Y-m-d H:i'),
                'unsubscribedAt' => $subscription->unsubscribed_at?->format('Y-m-d H:i'),
                'createdAt' => $subscription->created_at?->format('Y-m-d H:i'),
            ],
            'orders' => $profile->orders->map(fn (Order $order): array => [
                'id' => $order->id,
                'orderNumber' => $order->order_number,
                'status' => $order->status,
                'paymentStatus' => $order->payment_status,
                'totalCents' => $order->total_cents,
                'createdAt' => $order->created_at?->format('Y-m-d H:i'),
                // De que campanha ou automacao veio a compra (ou null).
                'attribution' => Attribution::label($order),
            ])->all(),
            'emails' => $profile->emails->map(fn (OutboundEmail $email): array => [
                'id' => $email->id,
                'family' => $email->family,
                'kind' => $email->kind,
                'status' => $email->status,
                'skipReason' => $email->skip_reason,
                'problem' => $email->problem,
                'createdAt' => $email->created_at?->format('Y-m-d H:i'),
                'sentAt' => $email->sent_at?->format('Y-m-d H:i'),
                'clicks' => (int) $email->getAttribute('clicks_total'),
                // O primeiro clique em qualquer link do email (null sem cliques).
                'clickedAt' => is_string($first = $email->getAttribute('first_clicked_at'))
                    ? CarbonImmutable::parse($first)->format('Y-m-d H:i')
                    : null,
            ])->all(),
            'emailsLimit' => Contacts::PROFILE_EMAILS,
            'notes' => $profile->notes->map(fn (ContactNote $note): array => [
                'id' => $note->id,
                'body' => $note->body,
                // Null quando a conta do autor saiu.
                'author' => $note->author?->name,
                'createdAt' => $note->created_at?->format('Y-m-d H:i'),
            ])->all(),
            // Apagar e so do dono (a rota tambem o exige).
            'canErase' => $request->user()?->isOwner() ?? false,
        ]);
    }

    /**
     * Tudo o que o CRM guarda sobre o contacto, num ficheiro JSON para
     * descarregar. O nome do ficheiro leva a data, nunca o email.
     */
    public function export(string $key): JsonResponse
    {
        $email = ContactKey::decode($key);

        abort_if($this->contacts->find($email) === null, 404);

        $filename = 'contacto-'.now()->format('Y-m-d').'.json';

        return response()->json(
            $this->privacy->export($email),
            200,
            [
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Cache-Control' => 'no-store, private',
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Apaga os dados de marketing (so o dono, com a password confirmada ha
     * pouco: ver as rotas). Nao procura o contacto primeiro: apagar duas
     * vezes nao faz mal, e a segunda ja nao o encontrava. A equipa e recusada
     * pelo `ContactPrivacy`, com o erro em `email`.
     */
    public function destroy(AdminActionRequest $request, string $key): RedirectResponse
    {
        $this->privacy->erase(ContactKey::decode($key));

        $this->toast('Dados de marketing apagados. As encomendas ficam.');

        return to_route('admin.marketing.contacts.index');
    }

    /**
     * A query string, lida sem confiar nela: um filtro so vale `'1'`, `'0'` ou
     * `''` (sem filtro), e um valor que nao e booleano (`?subscribed=talvez`,
     * um array) fica ignorado em vez de chegar ao `Contacts::list`, que o
     * recusava com uma excecao (um 500).
     *
     * @return array{q: string, subscribed: string, in_customer_base: string, suppressed: string}
     */
    private function filters(Request $request): array
    {
        $q = $request->query('q');

        $filters = ['q' => is_string($q) ? trim($q) : ''];

        foreach (Contacts::FILTERS as $name) {
            $value = $request->query($name);
            $bool = is_string($value) && trim($value) !== ''
                ? filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
                : null;

            $filters[$name] = match ($bool) {
                true => '1',
                false => '0',
                null => '',
            };
        }

        /** @var array{q: string, subscribed: string, in_customer_base: string, suppressed: string} $filters */
        return $filters;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(ContactRow $row): array
    {
        return [
            'key' => ContactKey::encode($row->email),
            'email' => $row->email,
            'name' => $row->name,
            'subscribed' => $row->subscribed,
            'inCustomerBase' => $row->inCustomerBase,
            'suppression' => $row->suppression,
            'ordersCount' => $row->ordersCount,
            'totalCents' => $row->totalCents,
            'lastOrderAt' => $row->lastOrderAt?->format('Y-m-d H:i'),
            'lastOrderAtShort' => ShortDate::of($row->lastOrderAt),
        ];
    }
}
