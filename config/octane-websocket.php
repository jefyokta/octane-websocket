<?php

return [
    'enabled' => env('OCTANE_WEBSOCKET', false),
    'key' => env('OCTANE_WS_KEY', 'app'),
    'secret' => env('OCTANE_WS_SECRET'),
    'origins' => explode(',', env('OCTANE_WS_ORIGINS', env('APP_URL', 'http://localhost'))),
    'internal_url' => env('OCTANE_WS_INTERNAL_URL', 'http://127.0.0.1:8000'),
    'connections_per_worker' => 1500,
    'channels_per_connection' => 32,
    'grant_rows' => 8192,
    'presence_rows' => 4096,
    'message_bytes' => 10240,
    'messages_per_minute' => 120,
    'lifetime' => 3600,
    'handlers' => [],
    'publisher' => null,
    'legacy' => null,
];
