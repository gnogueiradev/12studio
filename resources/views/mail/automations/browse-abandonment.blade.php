<x-mail::message>
@include('mail.automations.blocks.title', ['title' => __('emails.automations.browse_abandonment.title')])

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. As pecas, o botao e a saida ficam fixos.
Sem desconto. --}}
{!! $intro !!}

@include('mail.automations.blocks.viewed-items')
@include('mail.automations.blocks.shop-button', ['shopButtonLabel' => __('emails.automations.browse_abandonment.button')])

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
