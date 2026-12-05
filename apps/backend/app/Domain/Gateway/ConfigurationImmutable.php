<?php

declare(strict_types=1);

namespace App\Domain\Gateway;

use LogicException;

final class ConfigurationImmutable extends LogicException
{
    public static function forOperation(string $operation): self
    {
        return new self("configuration_versions is append-only ({$operation} rejected).");
    }
}
