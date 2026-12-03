{{-- O botao para a loja; o "viu e nao comprou" tem rotulo proprio (`$shopButtonLabel`). --}}
<x-mail::button :url="$shopLink">
{!! $shopButtonLabel ?? __('emails.common.view_shop') !!}
</x-mail::button>
