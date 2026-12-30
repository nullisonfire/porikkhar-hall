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


    /*
    |--------------------------------------------------------------------------
    | Porikkhar Hall services
    |--------------------------------------------------------------------------
    */

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    // Cloudflare R2 (S3-compatible object storage).
    'r2' => [
        'account_id' => env('R2_ACCOUNT_ID'),
        'access_key_id' => env('R2_ACCESS_KEY_ID'),
        'secret_access_key' => env('R2_SECRET_ACCESS_KEY'),
        'bucket' => env('R2_BUCKET'),
        // e.g. https://<account_id>.r2.cloudflarestorage.com
        'endpoint' => env('R2_ENDPOINT'),
        'region' => env('R2_REGION', 'auto'),
        'public_url' => env('R2_PUBLIC_URL'),
        'skip_verify' => env('R2_SKIP_VERIFY', false),
    ],

    // Cloudflare Turnstile (bot check on auth forms).
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY') ?: env('TURNSTILE_SECRET'),
        'secret' => env('TURNSTILE_SECRET') ?: env('TURNSTILE_SECRET_KEY'),
    ],

    // Upstash Redis REST (rate limiting / cache where a daemon is unavailable).
    'upstash' => [
        'redis_rest_url' => env('UPSTASH_REDIS_REST_URL'),
        'redis_rest_token' => env('UPSTASH_REDIS_REST_TOKEN'),
    ],

    // Cloudflare Realtime / Durable Objects live-support chat relay.
    'chat' => [
        'relay_url' => env('CHAT_RELAY_URL'),
        // Connect-token secret (cloudflare CHAT_TOKEN_SECRET). Legacy
        // CHAT_RELAY_SECRET accepted as fallback for older deployments.
        'token_secret' => env('CHAT_TOKEN_SECRET') ?: env('CHAT_RELAY_SECRET'),
        'relay_secret' => env('CHAT_RELAY_SECRET') ?: env('CHAT_TOKEN_SECRET'),
        // Distinct secret signing Laravel->relay internal broadcasts.
        'internal_secret' => env('CHAT_INTERNAL_SECRET'),
    ],

    // Google Gemini (AI question import; server-side key only).
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
    ],

    'frontend' => [
        'url' => env('FRONTEND_URL', 'http://localhost:5173'),
    ],

];
