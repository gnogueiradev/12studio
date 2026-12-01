{{-- A saida de um clique da familia do email (App\Automations\OptOutLink):
as ofertas para um cliente da base, a newsletter para um inscrito. --}}
<x-mail::subcopy>
@if ($optOutFamily === \App\Email\EmailFamily::MARKETING)
Recebes este email porque aceitaste receber novidades. Se não quiseres receber mais, [sai aqui]({{ $optOutLink }}).
@else
Recebes este email porque compraste na loja. Se não quiseres receber mais ofertas, [deixa de as receber aqui]({{ $optOutLink }}).
@endif
</x-mail::subcopy>
