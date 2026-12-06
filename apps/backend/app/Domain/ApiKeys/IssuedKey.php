<?php

declare(strict_types=1);

namespace App\Domain\ApiKeys;

use App\Models\ApiKey;

/**
 * Result of create/rotate: the stored key, the one-time secret (only for the 201 body),
 * the propagation outcome and, for rotate, the previous key after the change.
 */
final class IssuedKey
{
    public function __construct(
        public readonly ApiKey $key,
        public readonly GeneratedKey $secret,
        public readonly Propagation $propagation,
        public readonly ?ApiKey $previous = null,
    ) {}
}
