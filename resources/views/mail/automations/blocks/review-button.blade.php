{{-- O botao so com o link das opinioes gravado; sem ele, a linha de responder. --}}
@if ($reviewLink)
<x-mail::button :url="$reviewLink">
{!! __('emails.automations.review_request.button') !!}
</x-mail::button>
@else
{!! __('emails.automations.review_request.reply') !!}
@endif
