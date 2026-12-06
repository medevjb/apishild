<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

use RuntimeException;

/**
 * A JWKS URL fetch failure; `reason` is an openapi `JwksFetchReason`. The message never
 * contains resolved addresses or response bodies.
 */
final class JwksFetchFailed extends RuntimeException
{
    public const REASONS = [
        'not_https', 'port_not_allowed', 'internal_name', 'ip_denied_range', 'resolves_to_denied_range', 'unresolvable',
        'connect_failed', 'tls_failed', 'timeout', 'redirect_not_allowed', 'http_status', 'too_large', 'invalid_json',
        'invalid_jwks', 'no_usable_keys', 'too_many_keys',
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct("JWKS fetch failed: {$reason}.");
    }
}
