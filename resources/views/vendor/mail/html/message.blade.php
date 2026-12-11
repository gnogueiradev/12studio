{{-- O layout do Laravel, com o nome da loja das definicoes (e nao o APP_NAME) e o rodape no idioma do email.
O topo e a linha extra do rodape seguem o aspeto dos emails (App\Services\EmailAppearance). --}}
@inject('brand', 'App\Services\BrandSettings')
@inject('theme', 'App\Services\ThemeSettings')
@inject('emailAppearance', 'App\Services\EmailAppearance')
<x-mail::layout>
@isset($head)
<x-slot:head>
{!! $head !!}
</x-slot:head>
@endisset
{{-- Header: o logotipo do tema (so PNG/JPG), senao o nome; so o nome se o aspeto o pedir. Sem class="logo": o CSS do mail forca-a a 75x75. --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
@if ($emailAppearance->showsLogo() && ($logo = $theme->emailLogo()))
<img src="{{ $logo['url'] }}" alt="{{ $brand->name() }}"@if ($logo['width']) width="{{ $logo['width'] }}"@endif height="{{ $logo['height'] }}" style="height:{{ $logo['height'] }}px;max-height:{{ $logo['height'] }}px;width:auto;border:0">
@else
{{ $brand->name() }}
@endif
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer: a linha extra do aspeto (um <p> numa linha so, ja escapado) e o copyright. --}}
<x-slot:footer>
<x-mail::footer>
@if ($footerNote = $emailAppearance->footerHtml())
{!! $footerNote !!}

@endif
© {{ date('Y') }} {{ $brand->name() }}. {{ __('store.footer.rights') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
