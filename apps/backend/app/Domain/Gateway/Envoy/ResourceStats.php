<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Envoy;

/**
 * Subscription counters of one xDS resource type (contract §7.1).
 */
final readonly class ResourceStats
{
    public function __construct(
        public int $updateAttempt,
        public int $updateSuccess,
        public int $updateRejected,
        public int $updateFailure,
        public ?string $versionText,
    ) {}
}
