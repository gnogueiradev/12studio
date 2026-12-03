<x-mail::message>
@include('mail.automations.blocks.title', ['title' => __('emails.automations.win_back.title')])

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. O botao e a saida ficam fixos. Sem desconto. --}}
{!! $intro !!}

@include('mail.automations.blocks.shop-button')

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
