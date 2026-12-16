<?php

namespace App\Marketing;

use App\Customers\CustomerBase;
use App\Email\Suppressions;
use App\Models\Address;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CartReminderConsent;
use App\Models\Checkout;
use App\Models\ContactNote;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\EmailLink;
use App\Models\EmailSuppression;
use App\Models\NewsletterSubscription;
use App\Models\NotifySubscription;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboundEmail;
use App\Models\ProductReview;
use App\Models\ProductView;
use App\Models\PromoCode;
use App\Models\ReminderOptOut;
use App\Models\RepeatOffer;
use App\Models\StockAlert;
use App\Models\User;
use App\Shop\CartEmail;
use App\Shop\CartQuoter;
use App\Support\OrderPresenter;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Os direitos do RGPD no CRM: exportar tudo o que se guarda sobre uma pessoa e
 * apagar os dados de marketing.
 *
 * Apagar nunca toca na conta (so liga a recusa de ofertas,
 * `marketing_opt_out_at`), nas moradas nem nas encomendas: as encomendas sao
 * registo fiscal ate ao `orders:anonymize`. Pelo mesmo motivo ficam as
 * ofertas (`repeat_offers`) e os codigos pessoais ja usados, que apontam para
 * encomendas. Fica uma supressao `erasure` so com o hash, para a pessoa nao
 * voltar a receber nada; levanta-se quando ela se volta a inscrever
 * (`App\Newsletter\Subscriptions`).
 *
 * Os emails comparam-se como em `Contacts`: `lower(trim(email))` na BD contra
 * o `PromoCode::normalizeEmail` do PHP.
 */
class ContactPrivacy
{
    public function __construct(
        private readonly Suppressions $suppressions,
        private readonly CartEmail $cartEmail,
    ) {}

    /**
     * Tudo o que o CRM guarda sobre o email, para descarregar.
     *
     * @return array{
     *     email: string,
     *     account: array<string, mixed>|null,
     *     addresses: array<int, array<string, mixed>>,
     *     newsletter: array<string, mixed>|null,
     *     waitlist: array<int, array<string, mixed>>,
     *     customer_base: bool,
     *     orders: array<int, array<string, mixed>>,
     *     offers: array<int, array<string, mixed>>,
     *     promo_codes: array<int, array<string, mixed>>,
     *     emails: array<int, array<string, mixed>>,
     *     automation_runs: array<int, array<string, mixed>>,
     *     stock_alerts: array<int, array<string, mixed>>,
     *     carts: array<int, array{email_at: string|null, reminder_mode: string|null, lines: array<int, array<string, mixed>>, consent: string}>,
     *     reminder_consents: array<int, array{action: string, text_version: int, locale: string, verified: bool, source: string|null, created_at: string|null}>,
     *     reminder_opt_out: bool,
     *     product_views: array<int, array<string, mixed>>,
     *     notes: array<int, array<string, mixed>>,
     *     suppression: string|null,
     * }
     */
    public function export(string $email): array
    {
        $email = $this->normalize($email);

        $user = $this->byEmail(User::query()->customers(), $email)->orderBy('id')->first();
        $subscription = $this->byEmail(NewsletterSubscription::query(), $email)->orderBy('id')->first();

        $export = [
            'email' => $email,
            'account' => $user === null ? null : [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'nif' => $user->nif,
                'customer_type' => $user->customer_type,
                'created_at' => $this->date($user->created_at),
                'marketing_opt_out_at' => $this->date($user->marketing_opt_out_at),
            ],
            // As moradas da conta (revisao de seguranca de 2026-12-10: o art.
            // 15.º e "tudo", nao so o marketing).
            'addresses' => $user === null ? [] : Address::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Address $address): array => [
                    'name' => $address->name,
                    'line1' => $address->line1,
                    'line2' => $address->line2,
                    'postal_code' => $address->postal_code,
                    'city' => $address->city,
                    'country' => $address->country,
                    'phone' => $address->phone,
                    'nif' => $address->nif,
                    'is_default' => $address->is_default,
                    'created_at' => $this->date($address->created_at),
                ])->values()->all(),
            'newsletter' => $subscription === null ? null : [
                'status' => $subscription->status,
                'source' => $subscription->source,
                'consent_version' => $subscription->consent_version,
                'topics' => $subscription->topicList(),
                'created_at' => $this->date($subscription->created_at),
                'confirmation_sent_at' => $this->date($subscription->confirmation_sent_at),
                'confirmed_at' => $this->date($subscription->confirmed_at),
                'unsubscribed_at' => $this->date($subscription->unsubscribed_at),
            ],
            'waitlist' => $this->byEmail(NotifySubscription::query(), $email)
                ->orderBy('id')
                ->get()
                ->map(fn (NotifySubscription $waitlist): array => [
                    'created_at' => $this->date($waitlist->created_at),
                    'invited_at' => $this->date($waitlist->invited_at),
                ])->values()->all(),
            'customer_base' => CustomerBase::includes($email),
            'orders' => $this->byEmail(Order::query(), $email)
                ->with(['items.variant.product', 'etsyReceipt'])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (Order $order): array => [
                    'order_number' => $order->order_number,
                    'created_at' => $this->date($order->created_at),
                    'status' => $order->status,
                    'payment_status' => $order->payment_status,
                    'total_cents' => $order->total_cents,
                    'currency' => $order->currency,
                    // Campanha ou automacao de onde veio a compra (so o nome).
                    'attribution' => Attribution::label($order),
                    // Os dados pessoais que a encomenda guarda e o que se
                    // comprou (revisao de seguranca de 2026-12-10). A nota
                    // interna nao: e da equipa (as notas do contacto ja vao
                    // em `notes`).
                    'customer_name' => $order->customer_name,
                    'email' => $order->email,
                    'phone' => $order->phone,
                    'delivery_method' => $order->delivery_method,
                    'contact_preference' => $order->contact_preference,
                    'nif' => $order->nif,
                    'shipping_address' => $order->shipping_address,
                    'billing_address' => $order->billing_address,
                    'items' => $order->items->map(fn (OrderItem $item): array => [
                        'product' => $item->product_name,
                        'variant' => $item->variant_label,
                        'qty' => $item->qty,
                        'line_total_cents' => $item->line_total_cents,
                        'personalization' => OrderPresenter::personalization($item),
                    ])->values()->all(),
                    // As mensagens que o comprador da Etsy escreveu.
                    'etsy' => $order->etsyReceipt === null ? null : [
                        'buyer_message' => $order->etsyReceipt->buyer_message,
                        'gift_message' => $order->etsyReceipt->gift_message,
                    ],
                ])->values()->all(),
            'offers' => $this->byEmail(RepeatOffer::query(), $email)
                ->with(['order:id,order_number', 'promoCode:id,code'])
                ->orderBy('id')
                ->get()
                ->map(fn (RepeatOffer $offer): array => [
                    'order_number' => $offer->order?->order_number,
                    'code' => $offer->promoCode?->code,
                    'sent_at' => $this->date($offer->sent_at),
                    'reminded_at' => $this->date($offer->reminded_at),
                ])->values()->all(),
            'promo_codes' => $this->byEmail(PromoCode::query(), $email)
                ->withExists('redemptions')
                ->orderBy('id')
                ->get()
                ->map(fn (PromoCode $code): array => [
                    'code' => $code->code,
                    'channel' => $code->channel,
                    'type' => $code->type,
                    'value' => $code->value,
                    'expires_at' => $this->date($code->expires_at),
                    'is_active' => $code->is_active,
                    'used' => (bool) $code->getAttribute('redemptions_exists'),
                    'created_at' => $this->date($code->created_at),
                ])->values()->all(),
            'emails' => $this->byEmail(OutboundEmail::query(), $email)
                // Os cliques so em numeros e datas: os URLs levam tokens e
                // links assinados, por isso nunca saem.
                ->withSum('links as clicks_total', 'clicks')
                ->withMin('links as first_clicked_at', 'first_clicked_at')
                ->withMax('links as last_clicked_at', 'last_clicked_at')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (OutboundEmail $outbound): array => [
                    'family' => $outbound->family,
                    'kind' => $outbound->kind,
                    'status' => $outbound->status,
                    'skip_reason' => $outbound->skip_reason,
                    'problem' => $outbound->problem,
                    'created_at' => $this->date($outbound->created_at),
                    'sent_at' => $this->date($outbound->sent_at),
                    'clicks' => [
                        'count' => (int) $outbound->getAttribute('clicks_total'),
                        'first_clicked_at' => $this->aggregateDate($outbound->getAttribute('first_clicked_at')),
                        'last_clicked_at' => $this->aggregateDate($outbound->getAttribute('last_clicked_at')),
                    ],
                ])->values()->all(),
            'automation_runs' => $this->byEmail(AutomationRun::query(), $email)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (AutomationRun $run): array => [
                    'automation' => $run->automation,
                    'subject_type' => $run->subject_type,
                    'subject_id' => $run->subject_id,
                    'step' => $run->step,
                    'family' => $run->family,
                    'skip_reason' => $run->skip_reason,
                    'created_at' => $this->date($run->created_at),
                ])->values()->all(),
            'stock_alerts' => $this->byEmail(StockAlert::query(), $email)
                ->with(['variant.product', 'variant.color', 'variant.material'])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (StockAlert $alert): array => [
                    'product' => $alert->variant->product->name,
                    'variant' => CartQuoter::variantLabel($alert->variant),
                    'created_at' => $this->date($alert->created_at),
                    'notified_at' => $this->date($alert->notified_at),
                ])->values()->all(),
            // Os carrinhos que guardam este email (o passo 1 do checkout) e as
            // provas do consentimento para o lembrete. So os do proprio email:
            // nada de outras pessoas.
            'carts' => $this->byEmail(Cart::query(), $email)
                ->with(['items.variant.product', 'items.variant.color', 'items.variant.material'])
                ->orderBy('id')
                ->get()
                ->map(fn (Cart $cart): array => [
                    'email_at' => $this->date($cart->email_at),
                    // A caixa que viu ao dar o email (opt_in, opt_out ou
                    // nenhuma); so nos carrinhos antigos, a coluna ja nao se grava.
                    'reminder_mode' => $cart->reminder_mode,
                    'lines' => $cart->items->map(fn (CartItem $item): array => [
                        'product' => data_get($item, 'variant.product.name') ?? '#'.$item->variant_id,
                        'variant' => CartQuoter::variantLabel($item->variant),
                        'qty' => $item->qty,
                    ])->values()->all(),
                    'consent' => $this->cartEmail->consentFor($cart, $email) !== null
                        ? 'granted'
                        : ($this->cartEmail->refused($cart, $email) ? 'refused' : 'none'),
                ])->values()->all(),
            'reminder_consents' => $this->byEmail(CartReminderConsent::query(), $email)
                ->orderBy('id')
                ->get()
                ->map(fn (CartReminderConsent $consent): array => [
                    'action' => $consent->action,
                    'text_version' => $consent->text_version,
                    'locale' => $consent->locale,
                    // Dado por um cliente com sessao, com o email da conta.
                    'verified' => $consent->verified,
                    // De onde veio (`checkout`); nula nas provas antigas.
                    'source' => $consent->source,
                    'created_at' => $this->date($consent->created_at),
                ])->values()->all(),
            // Pediu "nao quero mais lembretes" (guarda-se so o hash).
            'reminder_opt_out' => ReminderOptOut::blocks($email),
            // So o produto, quantas vezes e quando (o registo das visitas, marketing.view_tracking).
            'product_views' => ProductView::query()
                ->whereIn('user_id', $this->byEmail(User::query()->customers(), $email)->select('id'))
                ->with('product:id,name')
                ->orderBy('first_viewed_at')
                ->orderBy('id')
                ->get()
                ->map(fn (ProductView $view): array => [
                    // Um produto apagado de vez (nao deve acontecer): o id, nunca um erro.
                    'product' => data_get($view, 'product.name') ?? '#'.$view->product_id,
                    'views' => $view->views,
                    'first_viewed_at' => $this->date($view->first_viewed_at),
                    'last_viewed_at' => $this->date($view->last_viewed_at),
                ])->values()->all(),
            'notes' => $this->byEmail(ContactNote::query(), $email)
                ->with('author:id,name')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (ContactNote $note): array => [
                    'body' => $note->body,
                    'author' => $note->author?->name,
                    'created_at' => $this->date($note->created_at),
                ])->values()->all(),
            // As conversas e o que o cliente e a loja escreveram nelas. As
            // notas internas da equipa nao saem; dos anexos so o nome.
            'conversations' => $this->byEmail(Conversation::query(), $email)
                ->with(['messages' => fn ($query) => $query->where('internal', false), 'attachments'])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (Conversation $conversation): array => [
                    'reference' => $conversation->reference(),
                    'type' => $conversation->type,
                    'status' => $conversation->status,
                    'subject' => $conversation->subject,
                    'name' => $conversation->name,
                    'email' => $conversation->email,
                    'phone' => $conversation->phone,
                    'personalization' => $conversation->personalization,
                    'created_at' => $this->date($conversation->created_at),
                    'closed_at' => $this->date($conversation->closed_at),
                    'messages' => $conversation->messages->map(fn (ConversationMessage $message): array => [
                        'author' => $message->author,
                        'body' => $message->body,
                        'created_at' => $this->date($message->created_at),
                        'attachments' => $conversation->attachments
                            ->where('conversation_message_id', $message->id)
                            ->map(fn (ConversationAttachment $attachment): string => $attachment->original_name)
                            ->values()->all(),
                    ])->values()->all(),
                ])->values()->all(),
            // As avaliacoes das encomendas deste email.
            'reviews' => ProductReview::query()
                ->whereIn('order_id', $this->byEmail(Order::query(), $email)->select('id'))
                ->with('product:id,name')
                ->orderBy('id')
                ->get()
                ->map(fn (ProductReview $review): array => [
                    'product' => data_get($review, 'product.name') ?? '#'.$review->product_id,
                    'rating' => $review->rating,
                    'comment' => $review->comment,
                    'status' => $review->status,
                    'created_at' => $this->date($review->created_at),
                ])->values()->all(),
            'suppression' => $this->suppressions->reasonFor($email),
        ];

        // Fica registado quem exportou, como no apagamento: so o hash.
        Log::info('Contacto: dados exportados.', [
            'email_hash' => Suppressions::hash($email),
            'user_id' => Auth::id(),
        ]);

        return $export;
    }

    /**
     * Apaga os dados de marketing do email, numa transacao. Pode correr duas
     * vezes. Recusa (ValidationException) o email de uma conta da equipa.
     */
    public function erase(string $email): void
    {
        $email = $this->normalize($email);

        if ($this->byEmail(User::query()->staff(), $email)->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Este email é de uma conta da equipa: não se apaga aqui.',
            ]);
        }

        DB::transaction(function () use ($email): void {
            $this->byEmail(NewsletterSubscription::query(), $email)->delete();
            $this->byEmail(NotifySubscription::query(), $email)->delete();
            $this->byEmail(ContactNote::query(), $email)->delete();
            $this->byEmail(StockAlert::query(), $email)->delete();
            // As visitas a produtos da conta (a conta fica).
            ProductView::query()
                ->whereIn('user_id', $this->byEmail(User::query()->customers(), $email)->select('id'))
                ->delete();
            // Os links com token antes das linhas a que pertencem.
            EmailLink::query()
                ->whereIn('outbound_email_id', $this->byEmail(OutboundEmail::query(), $email)->select('id'))
                ->delete();
            // As linhas da caixa de saida antes das corridas: a
            // `automation_run_id` nao tem chave estrangeira (ver a migracao).
            $this->byEmail(OutboundEmail::query(), $email)->delete();
            $this->byEmail(AutomationRun::query(), $email)->delete();

            // "Esta compra veio da campanha X" e dado dos cliques, nao fiscal:
            // sai com eles. As encomendas ficam iguais, so sem a origem, e os
            // checkouts sem o clique que levavam (os das encomendas, os com
            // este email e os da conta e dos carrinhos dela). Escrita direta
            // (`toBase`): o `updated_at` nao mexe.
            $orders = $this->byEmail(Order::query(), $email)->select('id');
            $accounts = $this->byEmail(User::query()->customers(), $email)->select('id');

            Checkout::query()
                ->whereNotNull('attribution')
                ->where(fn ($query) => $query
                    ->whereIn('order_id', $orders)
                    ->orWhereRaw("lower(trim(json_extract(customer, '$.email'))) = ?", [$email])
                    ->orWhereIn('user_id', $accounts)
                    ->orWhereIn('cart_id', Cart::query()->whereIn('user_id', $accounts)->select('id')))
                ->toBase()
                ->update(['attribution' => null]);

            $this->byEmail(Order::query(), $email)->toBase()->update([
                'attribution_link_id' => null,
                'attribution_source_type' => null,
                'attribution_source_id' => null,
                // E de onde chegou (UTMs, CampaignOrigin): o mesmo tipo de dado.
                ...array_fill_keys(CampaignOrigin::COLUMNS, null),
            ]);

            Checkout::query()
                ->where(fn ($query) => $query->whereNotNull('campaign_origin')->orWhereNotNull('meta_signals'))
                ->where(fn ($query) => $query
                    ->whereIn('order_id', $orders)
                    ->orWhereRaw("lower(trim(json_extract(customer, '$.email'))) = ?", [$email])
                    ->orWhereIn('user_id', $accounts)
                    ->orWhereIn('cart_id', Cart::query()->whereIn('user_id', $accounts)->select('id')))
                ->toBase()
                ->update(['campaign_origin' => null, 'meta_signals' => null]);

            // O email que um visitante deu no checkout e as provas do lembrete:
            // saem todos, sem sobrar uma prova que, depois de uma nova
            // inscricao a levantar a erasure, contasse como consentimento. O
            // `updated_at` dos carrinhos nao muda (escrita direta).
            // Nao se levanta o `reminder_opt_outs` (so o hash): "nao quero mais
            // lembretes" e uma oposicao e continua a valer, como a erasure, mesmo
            // que uma nova inscricao a levante (R14).
            $this->byEmail(Cart::query(), $email)
                ->toBase()
                ->update(['email' => null, 'email_at' => null, 'reminder_consent_id' => null, 'reminder_mode' => null]);
            // Anular o apontador de um carrinho que ja leva outro email e de proposito
            // e inofensivo: `consentFor` ja recusa um email que nao bate.
            Cart::query()
                ->whereIn('reminder_consent_id', $this->byEmail(CartReminderConsent::query(), $email)->select('id'))
                ->toBase()
                ->update(['reminder_consent_id' => null]);
            $this->byEmail(CartReminderConsent::query(), $email)->delete();

            // Os pessoais por usar deixam de servir; os usados ficam, presos a
            // uma encomenda.
            $this->byEmail(PromoCode::query(), $email)
                ->whereDoesntHave('redemptions')
                ->update(['is_active' => false]);

            // Fora da base de clientes, sem apagar a conta. A data da primeira
            // recusa nao muda.
            $this->byEmail(User::query()->customers(), $email)
                ->whereNull('marketing_opt_out_at')
                ->update(['marketing_opt_out_at' => now()]);

            $this->suppressions->suppress($email, EmailSuppression::REASON_ERASURE);
        });

        Log::info('Contacto: dados de marketing apagados.', [
            'email_hash' => Suppressions::hash($email),
            'user_id' => Auth::id(),
        ]);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function byEmail(Builder $query, string $email): Builder
    {
        // Sem joins: `email` e sempre a coluna da tabela do modelo.
        return $query->whereRaw('lower(trim(email)) = ?', [$email]);
    }

    private function normalize(string $email): string
    {
        $normalized = PromoCode::normalizeEmail($email);

        if ($normalized === null) {
            throw ValidationException::withMessages(['email' => 'Falta o email.']);
        }

        return $normalized;
    }

    private function date(?DateTimeInterface $date): ?string
    {
        return $date?->format(DateTimeInterface::ATOM);
    }

    /** O MIN/MAX de uma coluna de data chega como texto da BD (ou null). */
    private function aggregateDate(mixed $value): ?string
    {
        return is_string($value) ? $this->date(CarbonImmutable::parse($value)) : null;
    }
}
