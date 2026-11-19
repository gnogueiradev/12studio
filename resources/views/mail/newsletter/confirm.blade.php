<x-mail::message>
# Confirma a tua inscrição

Pediste para receber novidades e promoções da {{ $brand }} por email, 1 por mês. Carrega no botão para confirmares:

<x-mail::button :url="$confirmUrl">
Confirmar inscrição
</x-mail::button>

O link vale 7 dias. Se não foste tu, ignora este email: sem a confirmação, não recebes nada.

Obrigado,<br>
{{ $brand }}
</x-mail::message>
