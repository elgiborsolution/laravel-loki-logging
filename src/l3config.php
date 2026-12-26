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
    // records buffered before an in-request push (besides the push at the end of a request that logged an ERROR)
    'batch_size' => env('LOG_BATCH_SIZE', 100),
    'format' => env('LOG_FORMAT', '[{level_name}] {message}'),
    'loki' => [
        // empty = handler disabled (no buffering, nothing sent) until you point it at your Loki
        'server' => env('LOG_SERVER'),
        'username' => env('LOG_USERNAME', null),
        'password' => env('LOG_PASSWORD', null),
        // seconds; keep small: an ERROR log pushes synchronously at the end of the request
        'timeout' => env('LOG_TIMEOUT', 3),
        'connect_timeout' => env('LOG_CONNECT_TIMEOUT', 2),
    ],
];
