<?php

declare(strict_types=1);

namespace App\Domain\Webhooks;

use App\Domain\ApiKeys\Propagation;
use App\Models\WebhookSecret;
use SensitiveParameter;

/**
 * Result of adding a signing secret. `generated` holds the server-generated value for the
 * single 201 response and is null for a pasted secret (never echoed).
 */
final class IssuedWebhookSecret
{
    public function __construct(
        public readonly WebhookSecret $secret,
        #[SensitiveParameter] public readonly ?string $generated,
        public readonly Propagation $propagation,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['secret' => $this->secret->id, 'generated' => $this->generated === null ? null : '[redacted]'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('An issued webhook secret cannot be serialised.');
    }
}
