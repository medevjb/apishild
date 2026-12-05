<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Composition;

/**
 * One environment's fragment inside a composition: its id, snapshot digest and the
 * exact canonical bytes read from configuration_versions.
 */
final readonly class FragmentEntry
{
    public function __construct(
        public string $environmentId,
        public string $digest,
        public string $bytes,
    ) {}

    public function isEmpty(): bool
    {
        return $this->digest === Composer::EMPTY_FRAGMENT_DIGEST;
    }
}
