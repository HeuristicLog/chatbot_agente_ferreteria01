<?php

return [
    'app_id'        => env('META_APP_ID', ''),
    'app_secret'    => env('META_APP_SECRET', ''),
    'config_id'     => env('META_CONFIG_ID', ''),
    'graph_version' => env('META_GRAPH_VERSION', 'v22.0'),
    'graph_base_url'=> 'https://graph.facebook.com',
    'verify_token'  => env('META_WEBHOOK_VERIFY_TOKEN', 'castor_tech_provider_verify_2026'),
    'register_pin'  => env('META_DEFAULT_REGISTER_PIN', '123456'),

    // Limites preparados para Coexistencia (20 mps en coexistencia vs 80+ mps en Cloud API)
    'rate_limits' => [
        'cloud_api'   => 80,
        'coexistence' => 20,
    ],
];
