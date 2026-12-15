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
use App\Support\QueryText;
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
    public function __construct(
        private readonly Contacts $contacts,
        private readonly ContactPrivacy $privacy,
    ) {}

    /**
     * Os Contactos passaram para os Clientes: o endereco antigo (e os filtros
     * que alguem tenha guardado) segue para a lista nova, com os nomes novos.
     * Um valor que nao seja `1` ou `0` fica de fora.
     */
    public function index(Request $request): RedirectResponse
    {
        $query = [];

        $q = trim(QueryText::query($request, 'q', ''));

        if ($q !== '') {
            $query['search'] = $q;
        }

        foreach (['subscribed' => 'newsletter', 'in_customer_base' => 'base', 'suppressed' => 'suprimido'] as $old => $new) {
            $value = trim(QueryText::query($request, $old, ''));

            if (in_array($value, ['1', '0'], true)) {
                $query[$new] = $value;
            }
        }

        return redirect()->route('admin.clientes.index', $query, 301);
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
