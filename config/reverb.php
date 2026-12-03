<?php

return [
    'apps' => [
        'provider' => 'config',
        'apps' => [[
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            'allowed_origins' => array_map('trim', explode(',', env('REVERB_ALLOWED_ORIGINS', 'localhost,127.0.0.1,limitra.com.ng,www.limitra.com.ng'))),
            'ping_interval' => 60,
            'max_message_size' => 10_000,
            'accept_client_events_from' => 'none',
        ]],
    ],
];
