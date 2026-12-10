<x-mail::message>
# O email da tua conta mudou

Olá {{ $staffName }}, o email da tua conta da equipa passou de **{{ $previousEmail }}** para **{{ $newEmail }}**.

Feito por: {{ $by }}, em {{ now()->format('Y-m-d H:i') }}. As chaves de API e as aplicações ligadas à conta foram revogadas.

@if ($isOwner)
Se não foste tu, a conta pode estar nas mãos de outra pessoa: os links de reposição de password vão agora para o email novo. Trata disto já no servidor.
@else
Se não foste tu nem pediste ao dono da loja, avisa-o já: os links de reposição de password vão agora para o email novo.
@endif

{{ $brand }}
</x-mail::message>
