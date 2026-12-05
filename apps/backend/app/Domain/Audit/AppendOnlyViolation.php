<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use LogicException;

final class AppendOnlyViolation extends LogicException
{
    public static function forOperation(string $operation): self
    {
        return new self("audit_logs is append-only ({$operation} rejected).");
    }
}
