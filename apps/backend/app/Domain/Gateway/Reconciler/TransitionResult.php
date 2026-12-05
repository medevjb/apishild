<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Reconciler;

/**
 * Outcome of moving the files on disk to a target composition.
 */
final readonly class TransitionResult
{
    public function __construct(
        public bool $accepted,
        public bool $wroteAnything,
        public ?string $reason = null,
        public ?string $rejectedResource = null,
        public ?string $message = null,
    ) {}

    public static function ok(bool $wroteAnything): self
    {
        return new self(true, $wroteAnything);
    }

    public static function failure(bool $wroteAnything, string $reason, string $message, ?string $rejectedResource = null): self
    {
        return new self(false, $wroteAnything, $reason, $rejectedResource, $message);
    }
}
