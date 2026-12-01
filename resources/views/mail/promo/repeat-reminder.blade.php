<x-mail::message>
# O teu código está quase a expirar

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate).
O codigo, o desconto com a validade, o botao e a recusa ficam fixos aqui. --}}
{!! $intro !!}

<x-mail::panel>
**{{ $promoCode->code }}**
</x-mail::panel>

Vale **{{ $promoCode->value }} %** de desconto até {{ $promoCode->expires_at?->format('d/m/Y') }}. Só funciona com este email e só uma vez.

<x-mail::button :url="$shopUrl">
Ver a loja
</x-mail::button>

{!! $outro !!}

<x-mail::subcopy>
Recebes este email porque compraste na loja. Se não quiseres receber mais ofertas, [deixa de as receber aqui]({{ $unsubscribeLink }}).
</x-mail::subcopy>
</x-mail::message>
