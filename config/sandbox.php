<?php

return [
    'execute_url' => env('SANDBOX_EXECUTE_URL', 'http://sandbox:8080/execute'),
    'timeout' => (int) env('SANDBOX_TIMEOUT', 5),
    'parser_url' => env('SANDBOX_PARSER_URL', 'http://sandbox:8080/sync-repository'),
    'parser_timeout' => (int) env('SANDBOX_PARSER_TIMEOUT', 390),
    'auth_token' => env('SANDBOX_AUTH_TOKEN'),
];
