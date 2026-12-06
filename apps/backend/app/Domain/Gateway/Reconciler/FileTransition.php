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
 * Moves the files on disk to a target composition with the CDS/JWT/RDS ordering of
 * GATEWAY_CONTRACT §1.2 and §13.3, observing each write through the admin socket (§7.2,
 * ECDS counters for jwt.json).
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
     * The write steps from the files currently on disk to $target (contract §1.2 amended
     * by §13.3). CDS is classified by cluster names, JWT independently by provider names;
     * a name set that only grows (or is unchanged) is written before RDS, one that only
     * shrinks after it, and a mixed change writes a union before RDS and the final file
     * after it.
     *
     * @return list<array{resource: string, bytes: string, version: string}>
     */
    public function plan(Composition $target): array
    {
        $clustersOnDisk = $this->files->clustersOnDisk() ?? [];
        $providersOnDisk = $this->files->providersOnDisk() ?? [];

        $cdsCase = self::classify(array_map('strval', array_keys($clustersOnDisk)), $target->clusterNames());
        $jwtCase = self::classify(array_map('strval', array_keys($providersOnDisk)), $target->providerNames());

        $cds = ['resource' => 'cds', 'bytes' => $target->cdsBytes(), 'version' => $target->digest];
        $rds = ['resource' => 'rds', 'bytes' => $target->rdsBytes(), 'version' => $target->digest];
        $jwt = ['resource' => 'jwt', 'bytes' => $target->jwtBytes(), 'version' => $target->digest];

        $steps = [];

        if ($cdsCase === 'grow') {
            $steps[] = $cds;
        } elseif ($cdsCase === 'mixed') {
            $steps[] = ['resource' => 'cds', 'bytes' => $target->transitionalCdsBytes($clustersOnDisk), 'version' => 't:'.$target->digest];
        }

        if ($jwtCase === 'grow') {
            $steps[] = $jwt;
        } elseif ($jwtCase === 'mixed') {
            $steps[] = ['resource' => 'jwt', 'bytes' => $target->transitionalJwtBytes($providersOnDisk), 'version' => 't:'.$target->digest];
        }

        $steps[] = $rds;

        if ($cdsCase === 'shrink' || $cdsCase === 'mixed') {
            $steps[] = $cds;
        }

        if ($jwtCase === 'shrink' || $jwtCase === 'mixed') {
            $steps[] = $jwt;
        }

        return $steps;
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return 'grow'|'shrink'|'mixed'
     */
    private static function classify(array $old, array $new): string
    {
        $added = array_diff($new, $old);
        $removed = array_diff($old, $new);

        if ($removed === []) {
            return 'grow';      // pure add, or no name change
        }

        return $added === [] ? 'shrink' : 'mixed';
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

            // Identical bytes already loaded by Envoy: nothing to do. ECDS has no version
            // readout, so jwt.json is compared by bytes only (contract §13.3).
            if ($this->files->read($resource) === $step['bytes'] && (! $observe || $resource === 'jwt' || $this->servedVersion($resource) === $step['version'])) {
                continue;
            }

            // Fencing: never write without owning the global lock.
            $this->lock->assertOwned();
            $this->lock->keepAlive();

            $baseline = null;

            // ECDS ignores a resource whose content hash is unchanged: no config_reload, no
            // new version (Envoy v1.40.2 FilterConfigSubscription::onConfigUpdate returns
            // early). A jwt.json that differs only in version_info can therefore never be
            // observed, so write it (disk stays equal to the composition) without waiting.
            $unobservable = $resource === 'jwt' && self::sameJwtResources($this->files->read($resource), $step['bytes']);

            if ($observe && ! $unobservable) {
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

                // ECDS (jwt): accepted when config_reload moved and config_fail did not.
                if ($resource === 'jwt' ? $current->updateSuccess > $baseline->updateSuccess : $current->versionText === $expected) {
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

    /**
     * True when two jwt.json documents carry the same `resources` (only version_info may
     * differ). Unreadable or missing files are never "the same".
     */
    private static function sameJwtResources(?string $onDisk, string $next): bool
    {
        if ($onDisk === null) {
            return false;
        }

        $a = json_decode($onDisk, true);
        $b = json_decode($next, true);

        return is_array($a) && is_array($b)
            && array_key_exists('resources', $a) && array_key_exists('resources', $b)
            && $a['resources'] === $b['resources'];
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
