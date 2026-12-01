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
