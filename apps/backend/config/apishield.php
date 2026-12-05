<?php

return [

    /*
    | Host header allow-list (exact host names, no port). Requests with any other
    | Host are rejected with 400 in every environment, including local, to blunt
    | DNS-rebinding attacks against loopback ports (THREAT_MODEL T-WEB-10).
    | `backend` is the Compose service name used by the Next.js proxy.
    */
    'trusted_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('APP_TRUSTED_HOSTS', 'localhost,127.0.0.1,[::1],backend')),
    ))),

    'auth' => [
        // Failed logins allowed per (normalised email, client IP) within the decay window.
        'login_max_attempts' => (int) env('AUTH_LOGIN_MAX_ATTEMPTS', 5),
        'login_decay_seconds' => (int) env('AUTH_LOGIN_DECAY_SECONDS', 60),
        // Login requests allowed per client IP per minute (credential stuffing across emails).
        'login_per_ip_per_minute' => (int) env('AUTH_LOGIN_PER_IP_PER_MINUTE', 30),
    ],

    // Requests per minute per authenticated user (or IP) on /api/*.
    'api_rate_limit_per_minute' => (int) env('API_RATE_LIMIT_PER_MINUTE', 300),

    /*
    | Password for seeded demo users. Defaults to "password" only in local/testing;
    | the seeder refuses to run elsewhere unless DEMO_USER_PASSWORD is set, and
    | always refuses when APP_ENV=production.
    */
    'demo_user_password' => env('DEMO_USER_PASSWORD'),

];
