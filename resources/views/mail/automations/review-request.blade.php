<x-mail::message>
@include('mail.automations.blocks.title', ['title' => __('emails.automations.review_request.title')])

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. O botao (so com o link das opinioes
gravado), a linha de recurso e a saida ficam fixos. Nunca ha premio por opinar. --}}
{!! $intro !!}

@include('mail.automations.blocks.review-button')

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
