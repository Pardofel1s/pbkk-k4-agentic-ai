<?php

return [
    'enabled' => in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)
        && (bool) env('JEJAKSA_DEMO', false),
    'default_model' => 'qwen3.5:35b',
    'models' => [
        'qwen3.5:35b' => 'Qwen 3.5 · 35B',
        'qwen3.5:9b' => 'Qwen 3.5 · 9B',
        'qwen3:14b' => 'Qwen 3 · 14B',
    ],
    'client_password' => env('DEMO_CLIENT_PASSWORD') ?: env('DEMO_ANALYST_PASSWORD'),
];
