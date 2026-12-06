<?php

declare(strict_types=1);

namespace Tests\Support\Gateway;

use App\Domain\Gateway\Envoy\AccessLogStats;
use App\Domain\Gateway\Envoy\EnvoyAdmin;
use App\Domain\Gateway\Envoy\EnvoyAdminUnavailable;
use App\Domain\Gateway\Envoy\ResourceStats;
use App\Domain\Gateway\Envoy\ServerInfo;
use App\Domain\Gateway\Envoy\SubscriptionStats;
use App\Domain\Gateway\Reconciler\ConfigFiles;
use Closure;

/**
 * In-process stand-in for Envoy's filesystem xDS subscriptions plus its admin API. Every
 * stats read "polls" cds.json / rds.json / jwt.json in the config directory like Envoy's
 * inotify watch: a changed file counts an update_attempt, then either update_success (and
 * the document's version_info becomes version_text) or update_rejected (version_text keeps
 * the last accepted value), mirroring contract §7.1. For jwt.json (ECDS, §13.3) the
 * reported stats are config_reload / config_fail only, with no version readout.
 *
 * Rejection rules match the two broken-renderer corruptions (contract §10) plus any
 * marker added with rejectWhenContains(). Modes simulate an unreachable admin socket and
 * an Envoy that never picks files up (observe timeout).
 */
final class FakeEnvoyAdmin implements EnvoyAdmin
{
    public bool $unreachable = false;

    /** Envoy never notices file changes (observe_timeout). */
    public bool $frozen = false;

    /** Becomes unreachable after this many more stats calls (null = never). */
    public ?int $unreachableAfter = null;

    public string $nodeId = 'apishield-gateway-1';

    public string $version = '1.40.2';

    public string $state = 'LIVE';

    /**
     * Envoy's gRPC access-log counters (contract §14.8): null = not yet created (the logger
     * has not been used since start). restart() resets them like a real Envoy restart.
     */
    public ?int $alsLogsDropped = null;

    public ?int $alsFlushFailed = null;

    public ?int $alsConnectFail = null;

    /** @var array<string, list<string>> */
    private array $rejectMarkers = [
        'cds' => ['"connect_timeout":"'.BrokenFragmentRenderer::INVALID_DURATION.'"'],
        'rds' => ['"regex":"'.BrokenFragmentRenderer::INVALID_REGEX.'"'],
        'jwt' => ['"clock_skew_seconds":'.BrokenFragmentRenderer::INVALID_CLOCK_SKEW.','],
    ];

    /** @var array<string, array{attempt: int, success: int, rejected: int, version: string|null}> */
    private array $stats = [];

    /** @var array<string, string|null> last bytes Envoy looked at */
    private array $seen = [];

    public int $statsCalls = 0;

    /**
     * Called on every stats read after polling (simulates worker crashes, lock theft...).
     *
     * @var (Closure(self): void)|null
     */
    public ?Closure $afterPoll = null;

    /** Canonical `resources` of the last applied jwt.json (Envoy's ECDS config hash). */
    private ?string $jwtResources = null;

    public function __construct(private readonly string $directory)
    {
        $this->restart();
    }

    /**
     * Simulates an Envoy (re)start: counters reset and the files on disk are loaded.
     */
    public function restart(): void
    {
        $this->stats = [];
        $this->seen = [];
        $this->jwtResources = null;
        $this->alsLogsDropped = null;
        $this->alsFlushFailed = null;
        $this->alsConnectFail = null;

        foreach (array_keys(ConfigFiles::NAMES) as $resource) {
            $this->stats[$resource] = ['attempt' => 0, 'success' => 0, 'rejected' => 0, 'version' => null];
            $this->seen[$resource] = null;
        }

        $this->poll();
    }

    /**
     * Simulates the access logger running: entries written (counters exist, value 0) or
     * dropped / failed to flush (counters grow).
     */
    public function accessLog(int $dropped = 0, int $flushFailed = 0, int $connectFail = 0): self
    {
        $this->alsLogsDropped = ($this->alsLogsDropped ?? 0) + $dropped;
        $this->alsFlushFailed = ($this->alsFlushFailed ?? 0) + $flushFailed;
        $this->alsConnectFail = ($this->alsConnectFail ?? 0) + $connectFail;

        return $this;
    }

    public function rejectWhenContains(string $resource, string $marker): self
    {
        $this->rejectMarkers[$resource][] = $marker;

        return $this;
    }

    public function versionText(string $resource): ?string
    {
        return $this->stats[$resource]['version'];
    }

    public function subscriptionStats(): SubscriptionStats
    {
        $this->statsCalls++;
        $this->guard();

        if (! $this->frozen) {
            $this->poll();
        }

        if ($this->afterPoll !== null) {
            ($this->afterPoll)($this);
        }

        $build = fn (string $r): ResourceStats => new ResourceStats(
            $this->stats[$r]['attempt'],
            $this->stats[$r]['success'],
            $this->stats[$r]['rejected'],
            0,
            $this->stats[$r]['version'],
        );

        $jwt = $this->stats['jwt'];

        return new SubscriptionStats(
            $build('cds'),
            $build('rds'),
            new ResourceStats($jwt['attempt'], $jwt['success'], $jwt['rejected'], 0, null),
            new AccessLogStats($this->alsLogsDropped, $this->alsFlushFailed, $this->alsConnectFail),
        );
    }

    public function serverInfo(): ServerInfo
    {
        $this->guard();

        return new ServerInfo($this->nodeId, 'apishield-gateway', $this->version, $this->state);
    }

    private function guard(): void
    {
        if ($this->unreachableAfter !== null) {
            if ($this->unreachableAfter <= 0) {
                $this->unreachable = true;
            }

            $this->unreachableAfter--;
        }

        if ($this->unreachable) {
            throw new EnvoyAdminUnavailable(EnvoyAdminUnavailable::SOCKET_UNREACHABLE);
        }
    }

    private function poll(): void
    {
        foreach (ConfigFiles::NAMES as $resource => $name) {
            $path = $this->directory.'/'.$name;
            $bytes = is_file($path) ? (string) file_get_contents($path) : null;

            if ($bytes === null || $bytes === $this->seen[$resource]) {
                continue;
            }

            $this->seen[$resource] = $bytes;

            // Like Envoy's ECDS (FilterConfigSubscription::onConfigUpdate): a jwt.json whose
            // resources hash the same as the applied config is ignored, with no counter.
            if ($resource === 'jwt' && $this->jwtResources !== null && self::resources($bytes) === $this->jwtResources) {
                continue;
            }

            $this->stats[$resource]['attempt']++;

            if ($this->rejects($resource, $bytes)) {
                $this->stats[$resource]['rejected']++;

                continue;
            }

            $this->stats[$resource]['success']++;
            $this->stats[$resource]['version'] = self::versionInfo($bytes);

            if ($resource === 'jwt') {
                $this->jwtResources = self::resources($bytes);
            }
        }
    }

    private function rejects(string $resource, string $bytes): bool
    {
        if (self::versionInfo($bytes) === null) {
            return true;
        }

        foreach ($this->rejectMarkers[$resource] ?? [] as $marker) {
            if (str_contains($bytes, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The `resources` member, re-encoded canonically for comparison (null if unreadable).
     */
    private static function resources(string $bytes): ?string
    {
        $decoded = json_decode($bytes, true);

        return is_array($decoded) && array_key_exists('resources', $decoded)
            ? (string) json_encode($decoded['resources'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;
    }

    private static function versionInfo(string $bytes): ?string
    {
        $decoded = json_decode($bytes, true);

        return is_array($decoded) && is_string($decoded['version_info'] ?? null) ? $decoded['version_info'] : null;
    }
}
