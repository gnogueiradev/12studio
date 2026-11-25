<x-mail::message>
# Obrigado pela tua encomenda

Olá {{ $order->customer_name }}, registámos a encomenda **{{ $order->order_number }}**.

<x-mail::table>
| Artigo | Qt. | Total |
|:-------|:---:|------:|
@foreach ($order->items as $item)
| {{ $item->product_name }}{{ $item->variant_label ? ' — '.$item->variant_label : '' }} | {{ $item->qty }} | {{ number_format($item->line_total_cents / 100, 2, ',', ' ') }} € |
@endforeach
</x-mail::table>

@if ($order->discount_cents > 0)
Desconto ({{ $order->promo_code }}): −{{ number_format($order->discount_cents / 100, 2, ',', ' ') }} €
@endif

@if ($order->shipping_cents > 0)
Portes: {{ number_format($order->shipping_cents / 100, 2, ',', ' ') }} €
@endif

**Total: {{ number_format($order->total_cents / 100, 2, ',', ' ') }} €**

@if ($multibanco)
## Falta o pagamento por Multibanco

Paga num multibanco ou no homebanking, em "Pagamento de serviços", com estes dados:

<x-mail::panel>
Entidade: **{{ $multibanco['entity'] }}**<br>
Referência: **{{ $multibanco['reference'] }}**<br>
Valor: **{{ $multibanco['amount'] }}**<br>
Pagar até: **{{ $multibanco['until'] }}**
</x-mail::panel>

@if ($multibanco['url'])
<x-mail::button :url="$multibanco['url']">
Ver a referência
</x-mail::button>
@endif

Assim que o pagamento chegar, avisamos-te e começamos a preparar tudo.
@elseif ($order->payment_status !== 'paid')
Assim que o pagamento estiver confirmado, começamos a preparar tudo.
@endif

Obrigado,<br>
{{ $brand }}
</x-mail::message>
