{{-- A saida de um clique da familia do email (App\Automations\OptOutLink):
as ofertas para um cliente da base, a newsletter para um inscrito (com o
centro de preferencias, se o email o trouxer). O texto e neutro: nem todas as
automacoes sao ofertas (um carrinho, um pedido de opiniao). --}}
<x-mail::subcopy>
@if ($optOutFamily === \App\Email\EmailFamily::MARKETING)
Recebes este email porque aceitaste receber novidades.
@if (! empty($preferencesLink))
[Escolher os temas]({{ $preferencesLink }}) ou, se não quiseres receber mais emails destes, [sai aqui]({{ $optOutLink }}).
@else
Se não quiseres receber mais emails destes, [sai aqui]({{ $optOutLink }}).
@endif
@else
Recebes este email porque compraste na loja. Se não quiseres receber mais emails destes, [sai aqui]({{ $optOutLink }}).
@endif
</x-mail::subcopy>
