<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Politica de conteudo (CSP)
    |--------------------------------------------------------------------------
    |
    | Vale (bloqueia) desde a revisao de seguranca de 2026-11-27. O travao de
    | emergencia: se uma pagina partir em producao, CSP_REPORT_ONLY=true no
    | .env volta a so registar, sem deploy. Ver SecurityHeaders.
    |
    */

    'csp_report_only' => (bool) env('CSP_REPORT_ONLY', false),

    /*
    |--------------------------------------------------------------------------
    | Hosts aceites
    |--------------------------------------------------------------------------
    |
    | Em producao so se aceitam pedidos para o dominio do APP_URL (e os
    | subdominios dele, como o www), para localhost (o health check do
    | Jenkins e do Docker) e para estes, separados por virgulas. Um Host
    | forjado deixa de chegar aos links que a app gera. Ver bootstrap/app.php.
    |
    */

    'trusted_hosts' => (string) env('TRUSTED_HOSTS', ''),

];
