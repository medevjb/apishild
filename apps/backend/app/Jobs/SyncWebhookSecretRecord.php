<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Webhooks\WebhookSecretSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Retries the Redis write for one webhook_signature policy after the synchronous attempt
 * failed (GATEWAY_CONTRACT §16.5, backoff of §13.5.4). Carries only the policy id; it
 * rebuilds the record from the database each try, so it is idempotent and never holds
 * secret material.
 */
final class SyncWebhookSecretRecord implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 10;

    public int $timeout = 10;

    public function __construct(public readonly string $policyId)
    {
        $this->afterCommit();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [1, 2, 5, 10, 30, 60, 60, 60, 60, 60];
    }

    public function handle(WebhookSecretSync $sync): void
    {
        $sync->syncPolicy($this->policyId);
    }
}
