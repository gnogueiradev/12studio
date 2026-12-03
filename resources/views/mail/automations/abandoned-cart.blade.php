<x-mail::message>
@include('mail.automations.blocks.title', ['title' => __('emails.automations.abandoned_cart.title')])

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. A lista, o botao e a saida ficam fixos. --}}
{!! $intro !!}

@include('mail.automations.partials.items')

@include('mail.automations.blocks.recover-button')

{!! __('emails.common.cart_prices_note') !!}

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
