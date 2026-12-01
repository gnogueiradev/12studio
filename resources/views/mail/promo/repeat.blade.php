<x-mail::message>
# Obrigado pela tua compra

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. O codigo, as condicoes (com a validade),
o botao e a recusa ficam fixos aqui. --}}
{!! $intro !!}

<x-mail::panel>
**{{ $promoCode->code }}**
</x-mail::panel>

Vale **{{ $promoCode->value }} %** de desconto, nestas condições:

- válido até {{ $promoCode->expires_at?->format('d/m/Y') }};
- só funciona com este email e só uma vez;
- não acumula com outros códigos.

<x-mail::button :url="$shopUrl">
Ver a loja
</x-mail::button>

{!! $outro !!}

<x-mail::subcopy>
Recebes este email porque compraste na loja. Se não quiseres receber mais ofertas, [deixa de as receber aqui]({{ $unsubscribeLink }}).
</x-mail::subcopy>
</x-mail::message>
