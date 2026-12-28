<x-mail::message>
# {{ __('store.mail.withdrawal_title') }}

{{ __('store.mail.hello_plain') }}

{{ __('store.mail.withdrawal_body', ['reference' => $conversation->reference()]) }}

{{-- Uma tabela em HTML, sem linhas vazias: o que o cliente escreveu nao passa pelo markdown (nem links, nem titulos). Os dois pontos e o espaco separam as colunas na versao em texto. --}}
<table width="100%" cellpadding="6" cellspacing="0" role="presentation">
<tr><td colspan="2"><strong>{{ __('store.withdrawal.statement') }}</strong></td></tr>
<tr><td>{{ __('store.withdrawal.received_at') }}:</td><td> {{ $receivedAt }} ({{ __('store.withdrawal.timezone') }})</td></tr>
<tr><td>{{ __('store.withdrawal.order_number') }}:</td><td> {{ $orderNumber }}</td></tr>
<tr><td>{{ __('store.withdrawal.items') }}:</td><td> {{ preg_replace('/\s+/u', ' ', $items) }}</td></tr>
<tr><td>{{ __('store.form.name') }}:</td><td> {{ $conversation->name }}</td></tr>
<tr><td>{{ __('store.form.email') }}:</td><td> {{ $conversation->email }}</td></tr>
</table>

{{ __('store.mail.withdrawal_next') }}

<x-mail::button :url="$url">
{{ __('store.mail.view_conversation') }}
</x-mail::button>

{{ __('store.mail.private_link') }}

{{ __('store.mail.thanks') }}<br>
{{ $brand }}
</x-mail::message>
