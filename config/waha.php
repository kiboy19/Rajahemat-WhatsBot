<?php

return [
    'base_url' => env('WAHA_BASE_URL', 'http://waha:3000'),
    'api_key' => env('WAHA_API_KEY', ''),
    'webhook_hmac_secret' => env('WAHA_WEBHOOK_HMAC_SECRET', ''),
    'default_engine' => env('WAHA_DEFAULT_ENGINE', 'GOWS'),
    'pinned_image' => env('WAHA_PINNED_IMAGE', 'devlikeapro/waha:2026.6.1'),
    'connect_timeout' => (int) env('WAHA_CONNECT_TIMEOUT', 5),
    'timeout' => (int) env('WAHA_TIMEOUT', 25),
    'display_timezone' => env('WAHA_DISPLAY_TIMEZONE', 'Asia/Jakarta'),
];
