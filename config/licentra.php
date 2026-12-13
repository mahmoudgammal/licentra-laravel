<?php

return [
    'api_key' => env('LICENTRA_API_KEY'),
    'release_token' => env('LICENTRA_RELEASE_TOKEN'),
    'base_url' => env('LICENTRA_BASE_URL', 'https://licentra.net/api'),
    'timeout' => 10,
    'retries' => 2,
];
