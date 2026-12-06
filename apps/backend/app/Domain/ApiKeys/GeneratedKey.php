<?php

declare(strict_types=1);

namespace App\Domain\ApiKeys;

use SensitiveParameter;

/**
 * A freshly generated key. The raw value lives only in memory for the create/rotate
 * request and its 201 response; it is excluded from var_dump/print_r and serialisation.
 */
final class GeneratedKey
{
    public function __construct(
        #[SensitiveParameter] public readonly string $raw,
        public readonly string $envTag,
        public readonly string $prefix,
        public readonly string $digest,
    ) {}

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['envTag' => $this->envTag, 'prefix' => $this->prefix, 'raw' => '[redacted]'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('A generated API key cannot be serialised.');
    }
}
