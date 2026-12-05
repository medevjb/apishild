<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Reconciler;

use App\Domain\Gateway\Composition\Composition;
use App\Domain\Gateway\Envoy\EnvoyAdmin;
use App\Domain\Gateway\Envoy\EnvoyAdminUnavailable;
use App\Domain\Gateway\Envoy\ResourceStats;
use App\Domain\Gateway\Envoy\SubscriptionStats;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Sleep;

/**
 * Moves the files on disk to a target composition with the CDS/RDS ordering of
 * GATEWAY_CONTRACT §1.2, observing each write through the admin socket (§7.2).
 * Used for deployments and, with the same table, for LKG restores (§7.3).
 */
final class FileTransition
{
    public const POLL_MICROSECONDS = 250_000;

    public function __construct(
        private readonly ConfigFiles $files,
        private readonly EnvoyAdmin $admin,
        private readonly GatewayLock $lock,
        private readonly int $observeTimeoutSeconds,
    ) {}

    /**
     * The write steps from the clusters currently on disk to $target.
     *
     * @return list<array{resource: string, bytes: string, version: string}>
     */
    public function plan(Composition $target): array
    {
        $onDisk = $this->files->clustersOnDisk() ?? [];
        $old = array_map('strval', array_keys($onDisk));
        $new = $target->clusterNames();

        $cds = ['resource' => 'cds', 'bytes' => $target->cdsBytes(), 'version' => $target->digest];
        $rds = ['resource' => 'rds', 'bytes' => $target->rdsBytes(), 'version' => $target->digest];

        $added = array_diff($new, $old);
        $removed = array_diff($old, $new);

        if ($removed === []) {
            return [$cds, $rds];            // pure add, or no cluster change
        }

        if ($added === []) {
            return [$rds, $cds];            // pure removal
        }

        return [                            // mixed: union first
            ['resource' => 'cds', 'bytes' => $target->transitionalCdsBytes($onDisk), 'version' => 't:'.$target->digest],
            $rds,
            $cds,
        ];
    }

    /**
     * @param  Closure(): void|null  $onFirstRename  called right after the first rename
     * @param  bool  $observe  false only when Envoy is known to be down (boot-time sync)
     */
    public function apply(Composition $target, string $tag, ?Closure $onFirstRename = null, bool $observe = true): TransitionResult
    {
        $deadline = null;
        $wrote = false;

        foreach ($this->plan($target) as $step) {
            $resource = $step['resource'];

            if ($this->files->read($resource) === $step['bytes'] && (! $observe || $this->servedVersion($resource) === $step['version'])) {
                continue;   // identical bytes already loaded by Envoy: nothing to do
            }

            // Fencing: never write without owning the global lock.
            $this->lock->assertOwned();
            $this->lock->keepAlive();

            $baseline = null;

            if ($observe) {
                $baseline = $this->tryStats();

                if ($baseline === null) {
                    return TransitionResult::failure($wrote, 'gateway_unreachable', 'The gateway admin socket did not answer before writing '.strtoupper($resource).'.');
                }
            }

            try {
                $this->files->write($resource, $step['bytes'], $tag);
            } catch (ConfigWriteFailed $e) {
                return TransitionResult::failure($wrote, 'write_failed', $e->getMessage());
            }

            if (! $wrote) {
                $wrote = true;
                $deadline = CarbonImmutable::now()->addSeconds($this->observeTimeoutSeconds);

                if ($onFirstRename !== null) {
                    $onFirstRename();
                }
            }

            if ($baseline !== null) {
                $failure = $this->observe($resource, $step['version'], $baseline->for($resource), $deadline);

                if ($failure !== null) {
                    return $failure;
                }
            }
        }

        return TransitionResult::ok($wrote);
    }

    /**
     * Polls every 250 ms until accepted, rejected or the deadline (contract §7.2 step 3).
     */
    private function observe(string $resource, string $expected, ResourceStats $baseline, CarbonImmutable $deadline): ?TransitionResult
    {
        $reachable = false;
        $noticed = false;
        $label = strtoupper($resource);

        while (true) {
            $stats = $this->tryStats();

            if ($stats !== null) {
                $reachable = true;
                $current = $stats->for($resource);
                $noticed = $noticed || $current->updateAttempt > $baseline->updateAttempt;

                if ($current->updateRejected > $baseline->updateRejected) {
                    return TransitionResult::failure(true, 'envoy_rejected', "Envoy rejected the {$label} update.", $resource);
                }

                if ($current->versionText === $expected) {
                    return null;
                }
            }

            if (! CarbonImmutable::now()->lessThan($deadline)) {
                break;
            }

            $this->lock->keepAlive();
            Sleep::usleep(self::POLL_MICROSECONDS);
        }

        if (! $reachable) {
            return TransitionResult::failure(true, 'gateway_unreachable', "The gateway admin socket did not answer while observing the {$label} update.");
        }

        return TransitionResult::failure(true, 'observe_timeout', $noticed
            ? "Envoy did not confirm the {$label} update before the deadline."
            : "Envoy did not pick up the {$label} file before the deadline.");
    }

    private function servedVersion(string $resource): ?string
    {
        return $this->tryStats()?->for($resource)->versionText;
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
