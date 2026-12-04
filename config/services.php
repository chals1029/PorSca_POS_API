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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'paymongo' => [
        // This application intentionally has no production PayMongo mode.
        'mode' => env('PAYMONGO_MODE', 'sandbox'),
        'secret_key' => env('PAYMONGO_SECRET_KEY'),
        'webhook_secret' => env('PAYMONGO_WEBHOOK_SECRET'),
        'qr_expiry_seconds' => (int) env('PAYMONGO_QR_EXPIRY_SECONDS', 1800),
        'endpoint' => env('PAYMONGO_SANDBOX_ENDPOINT', 'https://api.paymongo.com/v1/payment_intents'),
        'encode_test_url' => filter_var(env('LOCAL_QR_ENCODE_PAYMONGO_SIMULATOR', false), FILTER_VALIDATE_BOOLEAN),
    ],

];
