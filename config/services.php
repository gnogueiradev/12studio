<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Entrar com o Google (laravel/socialite). Sem as duas chaves, o botao
    // nao aparece em /entrar. O retorno e um caminho relativo: o Socialite
    // junta-lhe o APP_URL, nunca o Host do pedido. Um so endereco, sem
    // idioma, para registar na consola do Google.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => '/entrar/google/retorno',
        // Um Google lento nao prende um worker do PHP: falha e volta a /entrar.
        'guzzle' => ['connect_timeout' => 5, 'timeout' => 10],
    ],

    // Meta (Facebook/Instagram): o Pixel na montra e a Conversions API no
    // servidor (App\Marketing\MetaPixel). Sem META_PIXEL_ID nada liga: nem o
    // script, nem a categoria "Publicidade" no aviso de cookies, nem o CSP.
    // Sem META_CAPI_TOKEN o Pixel corre, mas o servidor nao manda as compras.
    // META_TEST_EVENT_CODE (Events Manager -> Testar eventos) so para testar.
    'meta' => [
        'pixel_id' => env('META_PIXEL_ID'),
        'capi_token' => env('META_CAPI_TOKEN'),
        'test_event_code' => env('META_TEST_EVENT_CODE'),
        'graph_version' => env('META_GRAPH_VERSION', 'v25.0'),
    ],

    // Brevo (SMTP): o webhook de devolucoes e queixas vai em
    // /webhooks/email/{segredo}. Sem segredo, a rota responde 404.
    'brevo' => [
        'webhook_secret' => env('BREVO_WEBHOOK_SECRET'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
