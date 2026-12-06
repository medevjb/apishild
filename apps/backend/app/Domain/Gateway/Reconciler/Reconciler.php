<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Reconciler;

use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\Composition\Composition;
use App\Domain\Gateway\Composition\FragmentEntry;
use App\Domain\Gateway\Envoy\EnvoyAdmin;
use App\Domain\Gateway\Envoy\EnvoyAdminUnavailable;
use App\Domain\Gateway\GatewayState;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use App\Models\Environment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * The gateway reconciler (GATEWAY_CONTRACT §8.2), run by ReconcileGateway while holding
 * the global lock. Processes queued deployments oldest first; for each environment only
 * the newest queued deployment runs, older ones are superseded. The composition is the
 * candidate of one environment plus the last applied fragment of every other one, so a
 * rejection only fails that deployment and the LKG files are restored (ADR-0015 §1).
 *
 * Invariant (contract §7.3): outside a lock-holding step the disk holds either the LKG
 * composition or a composition Envoy accepted and that is recorded as applied.
 */
final class Reconciler
{
    public function __construct(
        private readonly GatewayLock $lock,
        private readonly GatewayState $state,
        private readonly Composer $composer,
        private readonly ConfigFiles $files,
        private readonly FileTransition $transition,
        private readonly DeploymentTransitions $deployments,
        private readonly RenderTimeChecks $checks,
        private readonly EnvoyAdmin $admin,
    ) {}

    /**
     * @param  int  $budgetSeconds  stop picking new deployments after this long
     * @return bool true when queued deployments remain (the caller re-dispatches)
     */
    public function run(int $lockWaitSeconds = 10, int $budgetSeconds = 70): bool
    {
        if (! $this->lock->acquire($lockWaitSeconds)) {
            return false;   // another holder processes the queue; the scheduler re-dispatches
        }

        $started = CarbonImmutable::now();

        try {
            while ($this->processNext()) {
                if ($started->diffInSeconds(CarbonImmutable::now()) >= $budgetSeconds) {
                    return ConfigurationDeployment::query()->where('state', 'queued')->exists();
                }
            }

            return false;
        } catch (LockLost|DeploymentMoved $e) {
            // Fenced out: stop without touching the disk; gateway:recover finishes it.
            Log::warning('Gateway reconciler stopped: '.$e->getMessage());

            return false;
        } finally {
            $this->lock->release();
        }
    }

    /**
     * Processes the oldest queued deployment. Returns false when the queue is empty.
     */
    public function processNext(): bool
    {
        $deployment = ConfigurationDeployment::query()
            ->where('state', 'queued')
            ->orderBy('queued_at')
            ->orderBy('id')
            ->first();

        if ($deployment === null) {
            return false;
        }

        $deployment = $this->supersedeOlder($deployment);
        $this->lock->keepAlive(true);

        $environment = Environment::withTrashed()->find($deployment->environment_id);

        if ($environment === null || $environment->trashed()) {
            $this->deployments->failed($deployment, 'environment_deleted', 'The environment was deleted before the configuration was deployed.');

            return true;
        }

        $this->deployments->toWriting($deployment);
        $this->deploy($deployment);

        return true;
    }

    /**
     * Only the newest queued deployment of an environment runs (contract §8.2 step 2).
     */
    private function supersedeOlder(ConfigurationDeployment $oldest): ConfigurationDeployment
    {
        $queued = ConfigurationDeployment::query()
            ->where('environment_id', $oldest->environment_id)
            ->where('state', 'queued')
            ->orderBy('queued_at')
            ->orderBy('id')
            ->get();

        /** @var ConfigurationDeployment $newest */
        $newest = $queued->last();

        foreach ($queued as $older) {
            if ($older->id !== $newest->id) {
                $this->deployments->supersede($older, $newest);
            }
        }

        return $newest;
    }

    private function deploy(ConfigurationDeployment $deployment): void
    {
        /** @var ConfigurationVersion $version */
        $version = ConfigurationVersion::query()->findOrFail($deployment->configuration_version_id);

        if (($failure = $this->checks->check($version)) !== null) {
            $this->deployments->failed($deployment, $failure[0], $failure[1]);

            return;
        }

        $others = $this->state->lastKnownGoodEntries($deployment->environment_id);

        foreach ($others as $entry) {
            if (! hash_equals($entry->digest, hash('sha256', $entry->bytes))) {
                $this->deployments->failed($deployment, 'digest_mismatch', 'A previously applied configuration failed its integrity check; nothing was written.');

                return;
            }
        }

        $candidate = $this->composer->compose([...$others, new FragmentEntry($deployment->environment_id, $version->digest, $version->fragment)]);
        $lkg = $this->lastKnownGood();
        $this->deployments->recordComposition($deployment, $candidate);

        try {
            $served = $this->admin->subscriptionStats();
        } catch (EnvoyAdminUnavailable) {
            $this->deployments->failed($deployment, 'gateway_unreachable', 'The gateway admin socket did not answer; nothing was written.');

            return;
        }

        // Envoy already serves exactly this composition (republish of LKG, or recovery).
        if ($served->cds->versionText === $candidate->digest && $served->rds->versionText === $candidate->digest
            && $this->files->read('cds') === $candidate->cdsBytes() && $this->files->read('rds') === $candidate->rdsBytes()
            && $this->files->read('jwt') === $candidate->jwtBytes()) {
            $this->deployments->applied($deployment);

            return;
        }

        $result = $this->transition->apply(
            $candidate,
            $deployment->id,
            fn () => $this->deployments->toObserving($deployment),
        );

        if ($result->accepted) {
            $this->deployments->applied($deployment);

            return;
        }

        $message = (string) $result->message;

        if ($result->wroteAnything) {
            $message .= $this->restore($lkg, 'restore-'.$deployment->id);
        }

        $this->deployments->failed($deployment, (string) $result->reason, $message, $result->rejectedResource);
    }

    /**
     * LKG restore (contract §7.3) with its own observation deadline. Returns a message
     * suffix describing the outcome.
     */
    public function restore(Composition $lkg, string $tag): string
    {
        $restore = $this->transition->apply($lkg, $tag);

        return $restore->accepted
            ? ' The last known good configuration was restored.'
            : ' The last known good configuration was written but its restore was not confirmed by Envoy.';
    }

    /**
     * The composition a deployment writes: its version plus every other environment's
     * last applied fragment (used by recovery to compare jwt.json bytes, §13.3).
     */
    public function candidateFor(ConfigurationDeployment $deployment): ?Composition
    {
        $version = ConfigurationVersion::query()->find($deployment->configuration_version_id);

        if ($version === null) {
            return null;
        }

        return $this->composer->compose([
            ...$this->state->lastKnownGoodEntries($deployment->environment_id),
            new FragmentEntry($deployment->environment_id, $version->digest, $version->fragment),
        ]);
    }

    /**
     * The composition built from every environment's current applied version.
     */
    public function lastKnownGood(): Composition
    {
        return $this->composer->compose($this->state->lastKnownGoodEntries());
    }
}
