<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Reconciler;

use App\Domain\Gateway\Envoy\EnvoyAdmin;
use App\Domain\Gateway\Envoy\EnvoyAdminUnavailable;
use App\Domain\Gateway\Envoy\SubscriptionStats;
use App\Jobs\ReconcileGateway;
use App\Models\ConfigurationDeployment;
use Illuminate\Support\Str;

/**
 * Crash recovery (contract §8.3), used by `gateway:recover` (scheduled every minute) and
 * `gateway:sync-files` (container start, before Envoy). Works only while holding the
 * global lock; because every reconciler step holds that lock, getting it means no worker
 * is mid-flight.
 */
final class GatewayRecovery
{
    public function __construct(
        private readonly GatewayLock $lock,
        private readonly Reconciler $reconciler,
        private readonly ConfigFiles $files,
        private readonly FileTransition $transition,
        private readonly DeploymentTransitions $deployments,
        private readonly EnvoyAdmin $admin,
    ) {}

    /**
     * @return array{locked: bool, temp_files_deleted: int, recovered: string|null, files_rewritten: bool, queued: bool}
     */
    public function recover(int $lockWaitSeconds = 0): array
    {
        $report = ['locked' => false, 'temp_files_deleted' => 0, 'recovered' => null, 'files_rewritten' => false, 'queued' => false];

        if (! $this->lock->acquire($lockWaitSeconds)) {
            return $report;
        }

        $report['locked'] = true;

        try {
            $report['temp_files_deleted'] = $this->files->deleteTemporaryFiles();

            $stats = $this->tryStats();

            /** @var ConfigurationDeployment|null $inFlight */
            $inFlight = ConfigurationDeployment::query()->whereIn('state', ['writing', 'observing'])->first();

            if ($inFlight !== null) {
                $report['recovered'] = $this->recoverInFlight($inFlight, $stats);
            }

            // Disk must hold LKG when nothing is in flight (fresh install, DB restore,
            // interrupted write). Observed when Envoy is up; written blind when it is not.
            $lkg = $this->reconciler->lastKnownGood();

            if ($this->files->read('cds') !== $lkg->cdsBytes() || $this->files->read('rds') !== $lkg->rdsBytes() || $this->files->read('jwt') !== $lkg->jwtBytes()) {
                $this->transition->apply($lkg, 'sync-'.Str::lower((string) Str::uuid7()), null, $this->tryStats() !== null);
                $report['files_rewritten'] = true;
            }

            $report['queued'] = ConfigurationDeployment::query()->where('state', 'queued')->exists();
        } finally {
            $this->lock->release();
        }

        if ($report['queued']) {
            dispatch(new ReconcileGateway);
        }

        return $report;
    }

    private function recoverInFlight(ConfigurationDeployment $deployment, ?SubscriptionStats $stats): string
    {
        $digest = $deployment->composition_digest;

        // The worker died after Envoy accepted: record it (never applied twice). jwt.json
        // has no version readout, so its bytes must equal the candidate's (§13.3).
        if ($digest !== null && $stats !== null && $stats->cds->versionText === $digest && $stats->rds->versionText === $digest
            && $this->files->read('jwt') === $this->reconciler->candidateFor($deployment)?->jwtBytes()) {
            $this->deployments->applied($deployment);

            return 'applied';
        }

        $message = 'The reconciler was interrupted.';

        if ($stats !== null) {
            $message .= $this->reconciler->restore($this->reconciler->lastKnownGood(), 'recover-'.$deployment->id);
        }

        $this->deployments->failed($deployment, 'reconciler_interrupted', $message);

        return 'failed';
    }

    private function tryStats(): ?SubscriptionStats
    {
        try {
            return $this->admin->subscriptionStats();
        } catch (EnvoyAdminUnavailable) {
            return null;
        }
    }
}
