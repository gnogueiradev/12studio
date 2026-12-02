<x-mail::message>
# O teu carrinho ficou guardado

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. A lista, o botao e a saida ficam fixos. --}}
{!! $intro !!}

@include('mail.automations.partials.items')

<x-mail::button :url="$recoverLink">
Voltar ao carrinho
</x-mail::button>

Os preços e o stock são os de hoje: confirmas tudo antes de pagar.

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
