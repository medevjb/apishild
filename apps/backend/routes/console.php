<?php

use App\Domain\ApiKeys\ApiKeySync;
use App\Domain\Gateway\Publishing\RendererUpgrade;
use App\Domain\Gateway\Reconciler\GatewayRecovery;
use App\Domain\JwtIssuers\JwksFetchFailed;
use App\Domain\JwtIssuers\JwtIssuerWriter;
use App\Domain\Telemetry\TelemetryPruner;
use App\Domain\Webhooks\WebhookSecretSync;
use App\Jobs\ReconcileGateway;
use App\Jobs\RecordGatewayHeartbeat;
use App\Jobs\RecoverGateway;
use App\Models\IdempotencyKey;
use App\Models\JwtIssuer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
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

/*
| Renderer upgrade (GATEWAY_CONTRACT §13.12, UPG-01): run by gateway-init BEFORE
| gateway:sync-files. Idempotent. An environment whose upgraded spec no longer validates
| is reported and keeps failing closed (503) until someone publishes; it does not stop
| the stack from starting.
*/
Artisan::command('gateway:upgrade-renderer', function (RendererUpgrade $upgrade): int {
    $report = $upgrade->run();

    foreach ($report['failed'] as $environmentId => $code) {
        $this->warn("Environment {$environmentId} was not upgraded ({$code}); publish it to restore traffic.");
    }

    $this->info(sprintf(
        'Renderer upgrade: %d version(s) queued, %d environment(s) already current or empty, %d failed.',
        count($report['upgraded']),
        $report['skipped'],
        count($report['failed']),
    ));

    return 0;
})->purpose('Re-publish every environment whose applied configuration was rendered by an older renderer');

/*
| Phase 3 runtime state (GATEWAY_CONTRACT §13.5.4, DOMAIN_MODEL §6.3).
*/
Artisan::command('api-keys:resync', function (ApiKeySync $sync): int {
    $result = $sync->resync();
    $this->info(sprintf('API key records written: %d, stale records deleted: %d.', $result['written'], $result['deleted']));

    return 0;
})->purpose('Write every active API key record to Redis and delete stale apikey:* records');

/*
| Phase 6 webhook signing secrets (GATEWAY_CONTRACT §16.5): same shape as api-keys:resync.
*/
Artisan::command('webhook-secrets:resync', function (WebhookSecretSync $sync): int {
    $result = $sync->resync();
    $this->info(sprintf('Webhook secret records written: %d, stale records deleted: %d.', $result['written'], $result['deleted']));

    return 0;
})->purpose('Write every webhook signing secret record to Redis (sealed) and delete stale whsec:* records');

Artisan::command('jwt-issuers:refresh', function (JwtIssuerWriter $writer): int {
    $refreshed = 0;
    $failed = 0;

    $issuers = JwtIssuer::query()
        ->where('jwks_source', 'url')
        ->whereIn('environment_id', static fn ($q) => $q->select('id')->from('environments')->whereNull('deleted_at'))
        ->orderBy('id')
        ->get();

    foreach ($issuers as $issuer) {
        try {
            $writer->refresh(null, $issuer);
            $refreshed++;
        } catch (JwksFetchFailed $e) {
            // Stored keys are kept; jwks_last_error records the reason (no audit row).
            $failed++;
            $this->warn("JWT issuer {$issuer->id}: refresh failed ({$e->reason}).");
        }
    }

    $this->info("JWT issuers refreshed: {$refreshed}, failed: {$failed}.");

    return 0;
})->purpose('Re-fetch the JWKS of every url-sourced JWT issuer (new keys reach the gateway on the next publish)');

Artisan::command('idempotency:purge', function (): int {
    $deleted = IdempotencyKey::query()->where('expires_at', '<', now())->delete();
    $this->info("Deleted {$deleted} expired idempotency keys.");

    return 0;
})->purpose('Delete expired idempotency keys');

/*
| Phase 4 telemetry retention (DOMAIN_MODEL §7.6). Not audited (system maintenance).
*/
Artisan::command('telemetry:prune', function (TelemetryPruner $pruner): int {
    foreach ($pruner->prune() as $table => $result) {
        $line = sprintf('%s: deleted %d row(s) older than %s in %d batch(es)%s.', $table, $result['deleted'], $result['cutoff'], $result['batches'], $result['complete'] ? '' : ' (batch limit reached; the next run continues)');
        Log::info('telemetry:prune '.$line);
        $this->info($line);
    }

    return 0;
})->purpose('Delete request logs, metric aggregates and ingestion stats older than their retention');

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
Schedule::command('api-keys:resync')->everyMinute()->withoutOverlapping()->name('api-keys-resync');
Schedule::command('webhook-secrets:resync')->everyMinute()->withoutOverlapping()->name('webhook-secrets-resync');
Schedule::command('telemetry:prune')->hourlyAt(17)->withoutOverlapping()->name('telemetry-prune');
Schedule::command('jwt-issuers:refresh')->everyFifteenMinutes()->withoutOverlapping()->name('jwt-issuers-refresh');
