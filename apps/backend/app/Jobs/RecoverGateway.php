<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Gateway\Reconciler\GatewayRecovery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Scheduled crash recovery (contract §8.3). Runs on the gateway queue because only the
 * horizon container mounts the config volume and the admin socket; never waits for the
 * lock.
 */
final class RecoverGateway implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 120;

    public function __construct()
    {
        $queue = config('apishield.gateway.queue');
        $this->onQueue(is_string($queue) ? $queue : 'gateway');
    }

    public function handle(GatewayRecovery $recovery): void
    {
        $recovery->recover(0);
    }
}
