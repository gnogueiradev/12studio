<x-mail::message>
# {!! __('emails.orders.confirmation.title') !!}

{{-- Sem o nome: numa compra sem conta e o que quem comprou escreveu, e o
email pode nao ser o dele (reverificacao de 2026-11-28). A introducao e o
fecho vem do template (App\Mail\Concerns\UsesEmailTemplate), sozinhos na sua
linha e na coluna 0. O texto fixo vem de lang/*/emails.php (`{!! !!}`: e
nosso, sem HTML) e o que vem da encomenda passa por `e()`; o dinheiro e os
nomes na lingua do email (`$mailLocale`). --}}
{!! $intro !!}

@if ($showOrderNumber)
{!! __('emails.common.order_number', ['number' => e($order->order_number)]) !!}

@endif
<x-mail::table>
| {!! __('emails.orders.confirmation.item') !!} | {!! __('emails.orders.confirmation.qty') !!} | {!! __('emails.orders.confirmation.line_total') !!} |
|:-------|:---:|------:|
@foreach ($order->items as $item)
@php
    // Dentro da celula da tabela: `<br>` entre linhas; o que o cliente
    // escreveu vai por MailFormat::inlineText (HTML e markdown neutralizados,
    // sem `|` nem quebras de linha, que estragariam a tabela).
    $personalization = collect(\App\Shop\Personalization\PersonalizationDisplay::pairs($item->variant?->product, $item->personalization ?? [], $mailLocale))
        ->map(fn (array $pair): string => '<br>↳ '.\App\Email\Locale\MailFormat::inlineText($pair['label']).': '.\App\Email\Locale\MailFormat::inlineText($pair['value']))
        ->implode('');
@endphp
| {{ \App\Email\Locale\ProductNames::forOrderItem($item, $mailLocale) }}{{ $item->variant_label ? ' — '.$item->variant_label : '' }}{!! $personalization !!} | {{ $item->qty }} | {{ $item->isGift() ? __('emails.orders.confirmation.gift') : \App\Email\Locale\MailFormat::money($item->line_total_cents, $mailLocale) }} |
@endforeach
</x-mail::table>

@if ($order->discount_cents > 0)
{!! __('emails.orders.confirmation.discount', ['code' => e($order->promo_code), 'amount' => e(\App\Email\Locale\MailFormat::money($order->discount_cents, $mailLocale))]) !!}
@endif

@if ($order->isHandDelivery() && filled($order->contact_preference))
{!! __('emails.orders.confirmation.hand_delivery', ['method' => e(__('store.checkout.delivery.contact.'.$order->contact_preference, [], $mailLocale))]) !!}
@elseif ($order->isHandDelivery())
{!! __('emails.orders.confirmation.hand_delivery_plain') !!}
@elseif ($order->shipping_cents > 0)
{!! __('emails.orders.confirmation.shipping', ['amount' => e(\App\Email\Locale\MailFormat::money($order->shipping_cents, $mailLocale))]) !!}
@endif

{!! __('emails.orders.confirmation.total', ['amount' => e(\App\Email\Locale\MailFormat::money($order->total_cents, $mailLocale))]) !!}

@if ($multibanco)
## {!! __('emails.orders.confirmation.multibanco_title') !!}

{!! __('emails.orders.confirmation.multibanco_how') !!}

@include('mail.orders.partials.multibanco')

@if (filled($order->shipping_address['postalCode'] ?? null))
{!! __($order->isHandDelivery() ? 'emails.orders.confirmation.hand_to' : 'emails.orders.confirmation.ship_to', ['postal_code' => e($order->shipping_address['postalCode']), 'city' => e($order->shipping_address['city'] ?? '')]) !!}
@endif

{!! __('emails.orders.confirmation.not_yours') !!}

@if ($multibanco['url'])
<x-mail::button :url="$multibanco['url']">
{!! __('emails.common.view_reference') !!}
</x-mail::button>
@endif

{!! __('emails.orders.confirmation.multibanco_next') !!}
@elseif ($order->payment_status !== 'paid')
{!! __('emails.orders.confirmation.pending_next') !!}
@endif

{!! $outro !!}
</x-mail::message>
