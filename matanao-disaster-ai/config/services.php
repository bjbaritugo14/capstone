<?php

return [

    'supabase' => [
        'url' => env('SUPABASE_URL'),
        'anon_key' => env('SUPABASE_ANON_KEY'),
        'media_email' => env('SUPABASE_MEDIA_EMAIL'),
        'media_password' => env('SUPABASE_MEDIA_PASSWORD'),
        'ca_bundle' => env('SUPABASE_CA_BUNDLE'),
        'evidence_storage' => env('EVIDENCE_STORAGE', 'local'),
    ],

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

    'ollama' => [
        'mode' => env('OLLAMA_MODE', env('APP_ENV', 'production') === 'production' ? 'cloud' : 'local'),
        'enabled' => env('OLLAMA_ENABLED', true),
        'base_url' => env('OLLAMA_BASE_URL', env('APP_ENV', 'production') === 'production' ? 'https://ollama.com' : 'http://127.0.0.1:11434'),
        'api_key' => env('OLLAMA_API_KEY'),
        'model' => env('OLLAMA_MODEL', ''),
        'connect_timeout' => env('OLLAMA_CONNECT_TIMEOUT', 3),
        'timeout' => env('OLLAMA_TIMEOUT', 30),
    ],

];
