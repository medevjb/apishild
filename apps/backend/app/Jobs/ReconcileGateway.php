<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Gateway\Reconciler\Reconciler;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Processes the deployment queue under the global lock (contract §8.1). No payload: it
 * always works on the database queue. Unique until processing starts, so at most one
 * copy waits while another runs; a publish committed while a run is finishing still
 * gets its own dispatch. Publish/rollback dispatch it after commit; the scheduler also
 * dispatches it every minute as a safety net.
 */
final class ReconcileGateway implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct()
    {
        $queue = config('apishield.gateway.queue');
        $this->onQueue(is_string($queue) ? $queue : 'gateway');
    }

    public function handle(Reconciler $reconciler): void
    {
        if ($reconciler->run()) {
            // Time budget used up with work left: continue in a fresh job.
            dispatch(new self);
        }
    }
}
