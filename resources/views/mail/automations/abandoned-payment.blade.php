<x-mail::message>
# Ficou uma compra a meio

{{-- Sem o nome: foi escrito por quem comprou e o email pode nao ser o dele.
A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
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
