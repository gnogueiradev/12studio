<x-mail::message>
@include('mail.automations.blocks.title', ['title' => \App\Mail\NewsletterWelcomeMail::title($showProducts, $bestSellers)])

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. As pecas (so nome e link, sem precos), o
botao e a saida da newsletter ficam fixos. --}}
{!! $intro !!}

@if ($showProducts)
@include('mail.automations.blocks.best-sellers')
@endif

@include('mail.automations.blocks.shop-button')

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
