<x-mail::message>
@include('mail.automations.blocks.title', ['title' => __('emails.automations.care_tips.title')])

{{-- A introducao (com os conselhos) e o fecho vem do template
(App\Mail\Concerns\UsesEmailTemplate), sozinhos na sua linha e na coluna 0.
A saida fica fixa. --}}
{!! $intro !!}

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
