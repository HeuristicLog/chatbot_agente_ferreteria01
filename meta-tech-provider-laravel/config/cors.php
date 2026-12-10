<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => ['http://localhost:5175', 'http://127.0.0.1:5175', 'http://localhost:8095'],
    'allowed_origins_patterns' => ['/^https?:\/\/localhost(:\d+)?$/', '/^https:\/\/.*\.ngrok-free\.dev$/'],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,
];
