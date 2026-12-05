<?php

use App\Domain\Gateway\Reconciler\GatewayRecovery;
use App\Jobs\ReconcileGateway;
use App\Jobs\RecordGatewayHeartbeat;
use App\Jobs\RecoverGateway;
use App\Models\IdempotencyKey;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| Gateway commands (docs/GATEWAY_CONTRACT.md §8.3). Both must run where the config
| volume and the admin socket are mounted (the horizon container).
*/

Artisan::command('gateway:sync-files {--wait=70 : Seconds to wait for the reconcile lock}', function (GatewayRecovery $recovery): int {
    $report = $recovery->recover(max(0, (int) $this->option('wait')));

    if (! $report['locked']) {
        $this->error('Could not acquire the gateway reconcile lock.');

        return 1;
    }

    $this->info(sprintf(
        'Gateway files in sync (rewritten: %s, temp files deleted: %d, in-flight deployment: %s, queued: %s).',
        $report['files_rewritten'] ? 'yes' : 'no',
        $report['temp_files_deleted'],
        $report['recovered'] ?? 'none',
        $report['queued'] ? 'yes' : 'no',
    ));

    return 0;
})->purpose('Write the last-known-good gateway composition (or the empty documents) to disk and recover an interrupted deployment');

Artisan::command('gateway:recover', function (GatewayRecovery $recovery): int {
    $report = $recovery->recover(0);
    $this->info($report['locked'] ? 'Recovery ran (in-flight deployment: '.($report['recovered'] ?? 'none').').' : 'Reconcile lock busy; nothing to do.');

    return 0;
})->purpose('Recover an interrupted gateway deployment if the reconcile lock is free');

Artisan::command('idempotency:purge', function (): int {
    $deleted = IdempotencyKey::query()->where('expires_at', '<', now())->delete();
    $this->info("Deleted {$deleted} expired idempotency keys.");

    return 0;
})->purpose('Delete expired idempotency keys');

/*
| Scheduling (`php artisan schedule:work` in the scheduler container). The heartbeat
| uses Laravel's sub-minute scheduling (schedule:run keeps dispatching every 15 s within
| the minute); it is dispatched as a queued job because only the horizon container
| mounts the admin socket. A self-rescheduling job was rejected: a single lost job (worker
| restart, Redis flush) would silently stop heartbeats, which is exactly what `stale`
| must detect, whereas the scheduler re-creates it every 15 s.
*/
Schedule::job(new RecordGatewayHeartbeat)->everyFifteenSeconds()->name('gateway-heartbeat');
Schedule::job(new RecoverGateway)->everyMinute()->name('gateway-recover');
Schedule::job(new ReconcileGateway)->everyMinute()->name('gateway-reconcile');
Schedule::command('idempotency:purge')->hourly();
