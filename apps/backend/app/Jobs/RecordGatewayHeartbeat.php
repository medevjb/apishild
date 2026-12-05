<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Gateway\Health\GatewayHeartbeat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * FR-17 heartbeat (contract §11), scheduled every 15 s. Read-only, no reconcile lock.
 * It runs on the default queue (in the horizon container, which mounts the admin
 * socket), so a long deployment on the gateway queue never delays it.
 */
final class RecordGatewayHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 10;

    public int $uniqueFor = 15;

    public function handle(GatewayHeartbeat $heartbeat): void
    {
        $heartbeat->record();
    }
}
