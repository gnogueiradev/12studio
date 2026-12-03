{{-- O layout do Laravel, com o nome da loja das definicoes (e nao o APP_NAME) e o rodape no idioma do email. --}}
@inject('brand', 'App\Services\BrandSettings')
@inject('theme', 'App\Services\ThemeSettings')
<x-mail::layout>
@isset($head)
<x-slot:head>
{!! $head !!}
</x-slot:head>
@endisset
{{-- Header: o logotipo do tema (so PNG/JPG), senao o nome. Sem class="logo": o CSS do mail forca-a a 75x75. --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
@if ($logo = $theme->emailLogo())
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

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} {{ $brand->name() }}. {{ __('store.footer.rights') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
