<?php

namespace App\Http\Controllers\Admin;

use App\Customers\CustomerEditing;
use App\Customers\PersonProfile;
use App\Http\Controllers\Controller;
use App\Marketing\Attribution;
use App\Marketing\ContactKey;
use App\Marketing\Contacts;
use App\Models\ContactNote;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Models\Tag;
use App\Models\User;
use App\Services\TagService;
use App\Support\LisbonTime;
use App\Support\ShortDate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A ficha unica de uma pessoa, um endereco por pessoa:
 * - com ficha (`users`), `/admin/clientes/{id}`;
 * - sem ficha, `/admin/clientes/contacto/{key}`, pela `ContactKey` (o email
 *   nunca vai no URL). A chave de quem tem ficha redireciona para o id.
 *
 * A equipa nunca tem ficha aqui: 404 pelos dois caminhos.
 */
class PersonController extends Controller
{
    public function __construct(private readonly TagService $tagService) {}

    /**
     * O endereco da ficha de um email: a ficha da conta mais antiga com esse
     * email (como na lista) ou, sem conta, a da chave. Para os enderecos
     * antigos dos Contactos e para as notas voltarem a ficha.
     */
    public static function urlForEmail(string $email): string
    {
        $userId = self::recordIdFor($email);

        return $userId === null
            ? route('admin.clientes.contact', ContactKey::encode($email))
            : route('admin.clientes.show', $userId);
    }

    /** A ficha (a conta de cliente mais antiga) com este email, ou null. */
    private static function recordIdFor(string $email): ?int
    {
        $normalized = PromoCode::normalizeEmail($email);

        if ($normalized === null) {
            return null;
        }

        $id = User::query()->customers()
            ->whereRaw('lower(trim(email)) = ?', [$normalized])
            ->min('id');

        return $id === null ? null : (int) $id;
    }

    public function show(Request $request, User $customer): Response
    {
        abort_if($customer->isStaff(), 404);

        return $this->render($request, PersonProfile::forUser($customer));
    }

    public function showContact(Request $request, string $key): Response|RedirectResponse
    {
        $email = ContactKey::decode($key);
        $userId = self::recordIdFor($email);

        // Quem tem ficha abre pelo id: um endereco por pessoa.
        if ($userId !== null) {
            return to_route('admin.clientes.show', $userId);
        }

        // Null so para quem os Contactos nao conhecem (a equipa incluida).
        $profile = PersonProfile::forEmail($email);

        abort_if($profile === null, 404);

        return $this->render($request, $profile);
    }

    private function render(Request $request, PersonProfile $profile): Response
    {
        $row = $profile->row;
        $user = $profile->user;
        $subscription = $profile->subscription;
        $contactKey = $row->email === null ? null : ContactKey::encode($row->email);
        $address = $user?->loadMissing('addresses')->addresses->first();

        return Inertia::render('admin/clientes/show', [
            'person' => [
                'key' => $row->key,
                'userId' => $row->userId,
                'email' => $row->email,
                'name' => $row->name,
                'origin' => $row->origin,
                'subscribed' => $row->subscribed,
                'inCustomerBase' => $row->inCustomerBase,
                'suppression' => $row->suppression,
                'customerType' => $row->customerType,
                'tags' => $row->tags,
                'ordersCount' => $row->ordersCount,
                'totalCents' => $row->totalCents,
                'lastOrderAt' => LisbonTime::format($row->lastOrderAt),
                'lastOrderAtShort' => ShortDate::of($row->lastOrderAt),
                // A chave das rotas por email (notas, exportar, apagar), ou
                // null sem email: sem notas nem dados de marketing.
                'contactKey' => $contactKey,
                // A lingua guardada (a da inscricao, senao a da conta), ou null.
                'locale' => $profile->locale(),
                // Com conta desde (o dia, em Lisboa); null sem ficha.
                'createdAt' => $this->day($user?->created_at),
                'usualChannel' => $profile->usualChannel(),
            ],
            'account' => $user === null ? null : [
                'id' => $user->id,
                'name' => $user->name,
                'phone' => $user->phone,
                'nif' => $user->nif,
                'adminNote' => $user->admin_note,
                'address' => $address === null ? null : [
                    'line1' => $address->line1,
                    'line2' => $address->line2,
                    'postalCode' => $address->postal_code,
                    'city' => $address->city,
                    'country' => $address->country,
                ],
            ],
            // Sem ficha, a conta (com outro email) onde as encomendas deste
            // email foram feitas: o cabecalho liga-a. Null nos outros casos.
            'ordersAccount' => $profile->ordersAccount === null ? null : [
                'id' => $profile->ordersAccount->id,
                'name' => $profile->ordersAccount->name,
            ],
            'subscription' => $subscription === null ? null : [
                'status' => $subscription->status,
                'source' => $subscription->source,
                'consentVersion' => $subscription->consent_version,
                // Os temas que aceitou (os de uma v1: o resumo mensal).
                'topics' => $subscription->topicList(),
                'confirmedAt' => LisbonTime::format($subscription->confirmed_at),
                'unsubscribedAt' => LisbonTime::format($subscription->unsubscribed_at),
                'createdAt' => LisbonTime::format($subscription->created_at),
            ],
            'orders' => $profile->orders->map(fn (Order $order): array => [
                'id' => $order->id,
                'orderNumber' => $order->order_number,
                'status' => $order->status,
                'paymentStatus' => $order->payment_status,
                'salesChannel' => $order->sales_channel,
                'totalCents' => $order->total_cents,
                'createdAt' => LisbonTime::format($order->created_at),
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
                'createdAt' => LisbonTime::format($email->created_at),
                'sentAt' => LisbonTime::format($email->sent_at),
                'clicks' => (int) $email->getAttribute('clicks_total'),
                // O primeiro clique em qualquer link do email (null sem cliques).
                'clickedAt' => is_string($first = $email->getAttribute('first_clicked_at'))
                    ? LisbonTime::format(CarbonImmutable::parse($first))
                    : null,
            ])->all(),
            'emailsLimit' => Contacts::PROFILE_EMAILS,
            // Os Emails enviados ja filtrados por esta pessoa; null sem email.
            'emailsHref' => $contactKey === null ? null : route('admin.marketing.emails.index', ['pessoa' => $contactKey], false),
            'notes' => $profile->notes->map(fn (ContactNote $note): array => [
                'id' => $note->id,
                'body' => $note->body,
                // Null quando a conta do autor saiu.
                'author' => $note->author?->name,
                'createdAt' => LisbonTime::format($note->created_at),
            ])->all(),
            // O modal de editar, so com ficha.
            'editing' => $user === null ? null : CustomerEditing::payload($user, $request->user()),
            'tagSuggestions' => $user === null ? [] : $this->tagService->suggestions(Tag::SCOPE_CUSTOMER),
            // Apagar e so do dono (as rotas tambem o exigem).
            'canErase' => $request->user()?->isOwner() ?? false,
        ]);
    }

    /** "2026-11-19", o dia em Lisboa. */
    private function day(?CarbonInterface $at): ?string
    {
        $formatted = LisbonTime::format($at);

        return $formatted === null ? null : substr($formatted, 0, 10);
    }
}
