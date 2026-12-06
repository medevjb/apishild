<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

use RuntimeException;

/**
 * A JWKS document that yields no storable key set (GATEWAY_CONTRACT §13.4.6.1).
 * `reason` is one of invalid_json, invalid_jwks, no_usable_keys, too_many_keys.
 */
final class JwksInvalid extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $dropped = 0)
    {
        parent::__construct("JWKS rejected: {$reason}.");
    }
}
