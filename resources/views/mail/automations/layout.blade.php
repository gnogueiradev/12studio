<x-mail::message>
@if (! empty($head))
<x-slot:head>
{!! $head !!}
</x-slot:head>
@endif
{{-- O layout gravado no template (App\Mail\Concerns\RendersTemplateLayout), pela
ordem gravada. Uma seccao e uma linha so de HTML, na coluna 0 e com uma linha em
branco a seguir: o CommonMark deixa-a como esta. Os blocos sao os partials do
Blade de hoje. Na parte de texto, cada seccao traz o seu texto no lugar do HTML.
A saida da familia e o aviso do back_in_stock ficam sempre no fim, fora do layout. --}}
@foreach ($entries as $entry)
@isset($entry['block'])
@include('mail.automations.blocks.'.$entry['block'], $entry['data'])
@else
{!! $entry['html'] !!}
@endisset

@endforeach
@if (! empty($optOutLink))
@include('mail.automations.partials.opt-out')
@endif
@if ($layoutKey === 'back_in_stock')
<x-mail::subcopy>
{!! __('emails.automations.back_in_stock.why') !!}
</x-mail::subcopy>
@endif
</x-mail::message>
