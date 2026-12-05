<?php

use App\Http\Middleware\VerifyCsrfToken;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Origins (host:port) whose browser requests receive session-cookie
    | authentication. The dashboard reaches Laravel through the Next.js proxy on
    | its own origin, so only the dashboard origins are listed. Direct calls to
    | the API port (curl) must send `Origin: http://localhost:3000` to use a
    | session. See ADR-0006.
    |
    */

    'stateful' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'SANCTUM_STATEFUL_DOMAINS',
            'localhost:3000,localhost:3001,127.0.0.1:3000,127.0.0.1:3001',
        )),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    */

    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | Personal access tokens are not used by APIShield (no bearer tokens for
    | the dashboard). First-party sessions are governed by config/session.php.
    |
    */

    'expiration' => null,

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | VerifyCsrfToken enforces the token in every environment, including the
    | test suite (Laravel's default skips CSRF while running unit tests).
    |
    */

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => VerifyCsrfToken::class,
    ],

];
