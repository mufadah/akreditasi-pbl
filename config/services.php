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

    'k1' => [
        'base_url' => env('K1_BASE_URL', env('K1_API_URL', 'http://akademik.fayra.my.id/api')),
        'url' => env('K1_API_URL', env('K1_BASE_URL', 'http://akademik.fayra.my.id/api')),
        'login_url' => env('K1_LOGIN_URL', 'http://akademik.fayra.my.id/api/auth/login'),
        'key' => env('K1_API_KEY', ''),
        'admin_email' => env('K1_ADMIN_EMAIL', ''),
        'admin_password' => env('K1_ADMIN_PASSWORD', ''),
        'admin_token' => env('K1_ADMIN_TOKEN', ''),
        'dosen_default_password' => env('K1_DOSEN_DEFAULT_PASSWORD', ''),
    ],

    'k3' => [
        'url' => env('K3_API_URL', ''),
        'key' => env('K3_API_KEY', ''),
    ],

    'pda' => [
        'link_check' => [
            'timeout' => (int) env('PDA_LINK_CHECK_TIMEOUT', 10),
            'connect_timeout' => (int) env('PDA_LINK_CHECK_CONNECT_TIMEOUT', 5),
            'max_redirects' => (int) env('PDA_LINK_CHECK_MAX_REDIRECTS', 5),
        ],
    ],

    'k2' => [
        'api_key' => env('K2_API_KEY', 'k2-secret-key-akreditasi'),
        'swagger_bypass_auth' => env('SWAGGER_BYPASS_AUTH', true),
        'bypass_auth' => env('BYPASS_AUTH', false),
    ],

];
