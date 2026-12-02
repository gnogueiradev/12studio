<x-mail::message>
@if ($preheader !== '')
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ $preheader }}</div>

@endif
{!! $body !!}

<x-mail::subcopy>
{{ $footer }}<br>
Recebes este email porque aceitaste receber novidades. [Escolher os temas]({{ $preferencesMarker }}) ou, se não quiseres receber mais, [sai aqui]({{ $unsubscribeMarker }}).
</x-mail::subcopy>
</x-mail::message>
