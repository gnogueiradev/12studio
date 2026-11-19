<x-mail::message>
# A loja abriu

Deixaste-nos o teu email para saberes quando a {{ $brand }} abrisse. Já abriu!

Se quiseres, também podes receber as novidades e promoções da {{ $brand }} por email, 1 por mês. Carrega no botão para confirmares:

<x-mail::button :url="$confirmUrl">
Quero receber a newsletter
</x-mail::button>

Sem este clique, não te mandamos mais nada. O link vale 7 dias.

Obrigado,<br>
{{ $brand }}
</x-mail::message>
