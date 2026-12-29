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
        'webhook_allowed_ips' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('PAYSTACK_WEBHOOK_ALLOWED_IPS', '')),
        ))),
    ],

    'redstar' => [
        'enabled' => filter_var(env('REDSTAR_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'base_url' => env('REDSTAR_BASE_URL'),
        'api_key' => env('REDSTAR_API_KEY'),
        'timeout' => ($v = env('REDSTAR_TIMEOUT')) !== null && $v !== '' ? (int) $v : 15,
        'sender_city' => ($v = env('REDSTAR_SENDER_CITY')) !== null && $v !== '' ? $v : 'LOS',
        'sender_town_id' => ($v = env('REDSTAR_SENDER_TOWN_ID')) !== null && $v !== '' ? (int) $v : 1,
        'sender_name' => ($v = env('REDSTAR_SENDER_NAME')) !== null && $v !== '' ? $v : 'Limitra',
        'sender_address' => ($v = env('REDSTAR_SENDER_ADDRESS')) !== null && $v !== '' ? $v : 'Lagos Warehouse',
        'sender_phone' => env('REDSTAR_SENDER_PHONE', ''),
        'default_weight_kg' => ($v = env('REDSTAR_DEFAULT_WEIGHT_KG')) !== null && $v !== '' ? (float) $v : 1.0,
        'default_pickup_type' => ($v = env('REDSTAR_DEFAULT_PICKUP_TYPE')) !== null && $v !== '' ? (int) $v : 1,
        'default_payment_type' => ($v = env('REDSTAR_DEFAULT_PAYMENT_TYPE')) !== null && $v !== '' ? $v : 'Prepaid',
        'default_delivery_type' => ($v = env('REDSTAR_DEFAULT_DELIVERY_TYPE')) !== null && $v !== '' ? $v : 'Normal',
        'location_cache_ttl' => ($v = env('REDSTAR_LOCATION_CACHE_TTL')) !== null && $v !== '' ? (int) $v : 86400,
        'fee_cache_ttl' => ($v = env('REDSTAR_FEE_CACHE_TTL')) !== null && $v !== '' ? (int) $v : 3600,
    ],

    'gig' => [
        'env' => env('GIG_ENV', 'development'),
        'booking_enabled' => filter_var(env('GIG_BOOKING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'base_url' => env(
            'GIG_BASE_URL',
            env('GIG_ENV', 'development') === 'production'
                ? 'https://thirdpartynode.theagilitysystems.com'
                : 'https://dev-thirdpartynode.theagilitysystems.com',
        ),
        'email' => env('GIG_EMAIL'),
        'password' => env('GIG_PASSWORD'),
        'timeout' => ($v = env('GIG_TIMEOUT')) !== null && $v !== '' ? (int) $v : 15,
        'sender_station_id' => ($v = env('GIG_SENDER_STATION_ID')) !== null && $v !== '' ? (int) $v : 4,
        'sender_name' => ($v = env('GIG_SENDER_NAME')) !== null && $v !== '' ? $v : 'Limitra',
        'sender_address' => ($v = env('GIG_SENDER_ADDRESS')) !== null && $v !== '' ? $v : 'Lagos Warehouse',
        'sender_locality' => ($v = env('GIG_SENDER_LOCALITY')) !== null && $v !== '' ? $v : 'Lagos',
        'sender_phone' => env('GIG_SENDER_PHONE', ''),
        'sender_latitude' => ($v = env('GIG_SENDER_LATITUDE')) !== null && $v !== '' ? (float) $v : 6.451,
        'sender_longitude' => ($v = env('GIG_SENDER_LONGITUDE')) !== null && $v !== '' ? (float) $v : 3.4844,
        'default_weight_kg' => ($v = env('GIG_DEFAULT_WEIGHT_KG')) !== null && $v !== '' ? (float) $v : 1.0,
        'default_vehicle_type' => ($v = env('GIG_DEFAULT_VEHICLE_TYPE')) !== null && $v !== '' ? (int) $v : 1,
        'default_pickup_options' => ($v = env('GIG_DEFAULT_PICKUP_OPTIONS')) !== null && $v !== '' ? (int) $v : 0,
        'default_special_package_id' => ($v = env('GIG_DEFAULT_SPECIAL_PACKAGE_ID')) !== null && $v !== '' ? (int) $v : 0,
        'token_cache_ttl' => ($v = env('GIG_TOKEN_CACHE_TTL')) !== null && $v !== '' ? (int) $v : 43200,
        'location_cache_ttl' => ($v = env('GIG_LOCATION_CACHE_TTL')) !== null && $v !== '' ? (int) $v : 86400,
        'fee_cache_ttl' => ($v = env('GIG_FEE_CACHE_TTL')) !== null && $v !== '' ? (int) $v : 3600,
    ],

    'google_maps' => [
        'api_key' => env('GOOGLE_MAPS_API_KEY', ''),
        'timeout' => ($v = env('GOOGLE_MAPS_TIMEOUT')) !== null && $v !== '' ? (int) $v : 10,
        'cache_ttl' => ($v = env('GOOGLE_MAPS_CACHE_TTL')) !== null && $v !== '' ? (int) $v : 86400,
        'nominatim_fallback' => filter_var(env('GOOGLE_MAPS_NOMINATIM_FALLBACK', true), FILTER_VALIDATE_BOOLEAN),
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
