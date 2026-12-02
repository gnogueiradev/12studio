<x-mail::message>
@if ($preheader !== '')
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ $preheader }}</div>

@endif
{!! $body !!}

<x-mail::subcopy>
{{ $footer }}<br>
@if ($family === \App\Email\EmailFamily::MARKETING)
Recebes este email porque aceitaste receber novidades. [Escolher os temas]({{ $preferencesMarker }}) ou, se não quiseres receber mais, [sai aqui]({{ $unsubscribeMarker }}).
@elseif ($family === \App\Email\EmailFamily::CUSTOMER)
Recebes este email porque és cliente da loja. Se não quiseres receber mais ofertas, [sai aqui]({{ $unsubscribeMarker }}).
@else
Recebes este email porque tens uma encomenda em curso na loja.
@endif
</x-mail::subcopy>
</x-mail::message>
