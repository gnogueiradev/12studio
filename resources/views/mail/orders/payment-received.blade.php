<x-mail::message>
# Recebemos o teu pagamento

Olá {{ $order->customer_name }}, o pagamento da encomenda **{{ $order->order_number }}** ({{ number_format($order->total_cents / 100, 2, ',', ' ') }} €) chegou.

Já estamos a preparar tudo. Avisamos-te quando a encomenda seguir.

Obrigado,<br>
{{ $brand }}
</x-mail::message>
