<?php

return [
    'api_key' => env('LICENTRA_API_KEY'),
    'base_url' => env('LICENTRA_BASE_URL', 'https://licentra.net/api'),
    'timeout' => 10,
    'retries' => 2,
];
