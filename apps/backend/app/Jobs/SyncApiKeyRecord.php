<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\ApiKeys\ApiKeySync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Retries the Redis write for one key after the synchronous attempt failed
 * (GATEWAY_CONTRACT §13.5.4). Carries only the key id; re-reads the row each try, so
 * it is idempotent and never holds secret material.
 */
final class SyncApiKeyRecord implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 10;

    public int $timeout = 10;

    public function __construct(public readonly string $apiKeyId)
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

    public function handle(ApiKeySync $sync): void
    {
        $sync->syncById($this->apiKeyId);
    }
}
