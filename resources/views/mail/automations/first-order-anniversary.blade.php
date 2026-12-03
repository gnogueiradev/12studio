<x-mail::message>
@include('mail.automations.blocks.title', ['title' => __('emails.automations.first_order_anniversary.title')])

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. O fecho ("ve o que ha de novo") vem antes
do botao, que o segue; a saida fica fixa. Sem desconto. --}}
{!! $intro !!}

{!! $outro !!}

@include('mail.automations.blocks.shop-button')

@include('mail.automations.partials.opt-out')
</x-mail::message>
