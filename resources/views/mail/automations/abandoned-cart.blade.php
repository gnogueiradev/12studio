<x-mail::message>
# {!! __('emails.automations.abandoned_cart.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. A lista, o botao e a saida ficam fixos. --}}
{!! $intro !!}

@include('mail.automations.partials.items')

<x-mail::button :url="$recoverLink">
{!! __('emails.common.back_to_cart') !!}
</x-mail::button>

{!! __('emails.common.cart_prices_note') !!}

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
