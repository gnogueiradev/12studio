<x-mail::message>
# Bem-vindo à 12studio

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate).
O codigo e as condicoes (com a validade) ficam fixos aqui. --}}
{!! $intro !!}

<x-mail::panel>
**{{ $promoCode->code }}**
</x-mail::panel>

Vale **{{ number_format($promoCode->value / 100, 2, ',', ' ') }} €** de desconto, nestas condições:

- compras a partir de {{ number_format($promoCode->min_subtotal_cents / 100, 2, ',', ' ') }} €;
- válido até {{ $promoCode->expires_at?->format('d/m/Y') }};
- só funciona com este email e só uma vez;
- não acumula com outros códigos.

{!! $outro !!}
</x-mail::message>
