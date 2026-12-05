<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

/**
 * Per-environment limits (DOMAIN_MODEL §5.10, CFG-09).
 */
final class Limits
{
    public const SERVICES = 50;

    public const TARGETS = 16;

    public const ROUTES = 200;

    public const FRAGMENT_BYTES = 262144;
}
