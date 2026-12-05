<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Rendering;

/**
 * Canonical fragment bytes and their snapshot digest (GATEWAY_CONTRACT §5.3).
 */
final readonly class RenderedFragment
{
    public string $digest;

    public function __construct(public string $bytes)
    {
        $this->digest = hash('sha256', $bytes);
    }

    public function size(): int
    {
        return strlen($this->bytes);
    }

    /**
     * @return array<string, mixed>
     */
    public function decode(): array
    {
        /** @var array<string, mixed> */
        return json_decode($this->bytes, true, 512, JSON_THROW_ON_ERROR);
    }
}
