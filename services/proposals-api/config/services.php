<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'partner' => [
        'url' => env('PARTNER_URL', 'http://partner-mock:4000'),
        'timeout' => (int) env('PARTNER_TIMEOUT', 3),
        'webhook_secret' => env('PARTNER_WEBHOOK_SECRET', 'dev-webhook-secret'),
    ],

    // avisos do burnbox; sem segredo (padrao) o endpoint fica desligado
    'burnbox' => [
        'webhook_secret' => env('BURNBOX_WEBHOOK_SECRET'),
    ],

];
