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

    'paystack' => [
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
    ],

    'redstar' => [
        'base_url' => env('REDSTAR_BASE_URL', 'http://rsmdev.westeurope.cloudapp.azure.com:89'),
        'api_key' => env('REDSTAR_API_KEY'),
        'timeout' => (int) env('REDSTAR_TIMEOUT', 15),
        'sender_city' => env('REDSTAR_SENDER_CITY', 'LOS'),
        'sender_town_id' => (int) env('REDSTAR_SENDER_TOWN_ID', 1),
        'sender_name' => env('REDSTAR_SENDER_NAME', 'Limitra'),
        'sender_address' => env('REDSTAR_SENDER_ADDRESS', 'Lagos Warehouse'),
        'sender_phone' => env('REDSTAR_SENDER_PHONE', ''),
        'default_weight_kg' => (float) env('REDSTAR_DEFAULT_WEIGHT_KG', 1.0),
        'default_pickup_type' => (int) env('REDSTAR_DEFAULT_PICKUP_TYPE', 1),
        'default_payment_type' => env('REDSTAR_DEFAULT_PAYMENT_TYPE', 'Prepaid'),
        'default_delivery_type' => env('REDSTAR_DEFAULT_DELIVERY_TYPE', 'Normal'),
        'location_cache_ttl' => (int) env('REDSTAR_LOCATION_CACHE_TTL', 86400),
        'fee_cache_ttl' => (int) env('REDSTAR_FEE_CACHE_TTL', 3600),
    ],

    'supplier' => [
        'base_url' => env('SUPPLIER_SERVICE_URL'),
        'secret' => env('SUPPLIER_SERVICE_SECRET'),
        'timeout' => (int) env('SUPPLIER_SERVICE_TIMEOUT', 20),
        'retries' => (int) env('SUPPLIER_SERVICE_RETRIES', 2),
    ],

    'exchange_rates' => [
        'base_url' => env('EXCHANGE_RATE_API_URL', 'https://open.er-api.com/v6'),
        'naira_markup' => (float) env('EXCHANGE_RATE_NAIRA_MARKUP', 100),
        'currencies' => array_values(array_filter(array_map(
            static fn (string $currency): string => strtoupper(trim($currency)),
            explode(',', (string) env('EXCHANGE_RATE_CURRENCIES', 'USD,GBP,EUR,CNY')),
        ))),
        'timeout' => (int) env('EXCHANGE_RATE_TIMEOUT', 10),
        'retries' => (int) env('EXCHANGE_RATE_RETRIES', 2),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', env('APP_URL', 'http://localhost').'/api/v1/auth/social/google/callback'),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT_URI', rtrim(env('FRONTEND_URL', env('APP_URL', 'http://localhost')), '/').'/auth/callback?provider=facebook'),
    ],

    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID'),
        'client_secret' => env('APPLE_CLIENT_SECRET'),
        'redirect' => env('APPLE_REDIRECT_URI', env('APP_URL', 'http://localhost').'/api/v1/auth/social/apple/callback'),
    ],

];
