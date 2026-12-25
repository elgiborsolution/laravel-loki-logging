<?php
return [
    'context' => [
        'application' => env('LOG_APP', env('APP_NAME')),
        'type' => '{level_name}'
    ],
    // context keys promoted to Loki labels (keep low-cardinality); other context is appended to the line as JSON
    'label_keys' => [],
    // max lines kept in the buffer when Loki is down; oldest are dropped beyond this
    'buffer_max_lines' => env('LOG_BUFFER_MAX_LINES', 10000),
    'format' => env('LOG_FORMAT', '[{level_name}] {message}'),
    'loki' => [
        'server' => env('LOG_SERVER', 'https://logging.app'),
        'username' => env('LOG_USERNAME', null),
        'password' => env('LOG_PASSWORD', null),
        // seconds; keep small: an ERROR log pushes synchronously at the end of the request
        'timeout' => env('LOG_TIMEOUT', 5),
        'connect_timeout' => env('LOG_CONNECT_TIMEOUT', 2),
    ],
];
