{{-- O email de exemplo do aspeto dos emails (App\Mail\EmailAppearanceSampleMail): um pouco de tudo, com texto fixo. --}}
<x-mail::message>
<x-slot:head>
{!! $head !!}
</x-slot:head>
# Olá, Ana

Isto é um exemplo, com o aspeto proposto. O texto corrido dos emails, **um negrito** e [um link para a loja]({{ $shopUrl }}).

<x-mail::button :url="$shopUrl">
Ver a loja
</x-mail::button>

<x-mail::panel>
Entidade: 12345<br>
Referência: 123 456 789<br>
Valor: 24,90 €
</x-mail::panel>

<x-mail::table>
| Peça | Qtd. | Preço |
| :--- | :---: | ---: |
| Vaso Geométrico | 1 | 18,00 € |
| Porta-chaves | 2 | 6,90 € |
</x-mail::table>

{!! $sectionsHtml !!}

<x-mail::subcopy>
O texto pequeno do fim (a saída da newsletter, as notas). Os links aqui também seguem a cor dos links: [gerir preferências]({{ $shopUrl }}).
</x-mail::subcopy>
</x-mail::message>
