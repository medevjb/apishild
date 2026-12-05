<?php

/*
| The dashboard reaches the API through the Next.js proxy on the same origin
| (ADR-0006), so no cross-origin access is granted to any path.
*/
return [
    'paths' => [],
    'allowed_methods' => [],
    'allowed_origins' => [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => [],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
