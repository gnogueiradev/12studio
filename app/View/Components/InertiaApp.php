<?php

namespace App\View\Components;

use Inertia\View\Components\App;

/**
 * O <x-inertia::app /> com o JSON da pagina escapado para HTML (ver
 * App\Support\SafePageJson). Serve tanto a resposta do SSR como a do PHP.
 */
class InertiaApp extends App
{
    public function render(): string
    {
        return <<<'blade'
@if($response)
{!! \App\Support\SafePageJson::ssrBody($response->body) !!}
@else
<script data-page="{{ $id }}" type="application/json">{!! \App\Support\SafePageJson::escape($pageJson) !!}</script><div id="{{ $id }}"></div>
@endif
blade;
    }
}
