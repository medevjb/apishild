<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

/**
 * Per-environment limits (DOMAIN_MODEL §5.10 and §6.9, CFG-09).
 */
final class Limits
{
    public const SERVICES = 50;

    public const TARGETS = 16;

    public const ROUTES = 200;

    public const FRAGMENT_BYTES = 262144;

    /** Phase 3 (DOMAIN_MODEL §6.9). */
    public const CONSUMERS = 1000;

    public const ACTIVE_KEYS_PER_CONSUMER = 10;

    public const JWT_ISSUERS = 20;

    public const POLICIES = 100;
}
