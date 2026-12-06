<?php

declare(strict_types=1);

namespace App\Domain\ApiKeys;

/**
 * Outcome of the after-commit Redis write (`meta.propagation`, API.md §14).
 */
final class Propagation
{
    public string $status = ApiKeySync::PENDING;
}
