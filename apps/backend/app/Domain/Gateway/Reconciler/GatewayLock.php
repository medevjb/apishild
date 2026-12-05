<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Reconciler;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Str;
use LogicException;

/**
 * The single global reconciler lock `gateway:reconcile` (ADR-0015 §1, contract §8.1):
 * TTL 60 s, a per-holder owner token, renewed every 10 s while held, and checked before
 * every file write (fencing).
 */
final class GatewayLock
{
    public const NAME = 'gateway:reconcile';

    public const TTL_SECONDS = 60;

    public const REFRESH_EVERY_SECONDS = 10;

    private ?Lock $lock = null;

    private float $refreshedAt = 0.0;

    public function __construct(
        private readonly CacheFactory $cache,
        private readonly ?string $store,
    ) {}

    /**
     * @param  int  $waitSeconds  0 = do not wait
     */
    public function acquire(int $waitSeconds = 0): bool
    {
        $store = $this->cache->store($this->store)->getStore();

        if (! $store instanceof LockProvider) {
            throw new LogicException('The gateway lock store must support atomic locks.');
        }

        $lock = $store->lock(self::NAME, self::TTL_SECONDS, (string) Str::uuid7());

        $acquired = $waitSeconds > 0 ? $this->block($lock, $waitSeconds) : $lock->get();

        if ($acquired === false) {
            return false;
        }

        $this->lock = $lock;
        $this->refreshedAt = self::now();

        return true;
    }

    /**
     * Throws when the lock is no longer ours.
     */
    public function assertOwned(): void
    {
        if ($this->lock === null || ! method_exists($this->lock, 'isOwnedByCurrentProcess') || ! $this->lock->isOwnedByCurrentProcess()) {
            throw new LockLost('The gateway reconcile lock is no longer held.');
        }
    }

    /**
     * Renews the TTL when the last renewal is older than 10 s.
     */
    public function keepAlive(bool $force = false): void
    {
        if ($this->lock === null) {
            return;
        }

        if (! $force && self::now() - $this->refreshedAt < self::REFRESH_EVERY_SECONDS) {
            return;
        }

        if (! method_exists($this->lock, 'refresh') || ! $this->lock->refresh(self::TTL_SECONDS)) {
            throw new LockLost('The gateway reconcile lock could not be renewed.');
        }

        $this->refreshedAt = self::now();
    }

    public function release(): void
    {
        $this->lock?->release();
        $this->lock = null;
    }

    /**
     * Seconds (Carbon clock, so tests can travel in time consistently with the lock store).
     */
    private static function now(): float
    {
        return CarbonImmutable::now()->getPreciseTimestamp(3) / 1000;
    }

    private function block(Lock $lock, int $seconds): bool
    {
        $deadline = microtime(true) + $seconds;

        do {
            if ($lock->get() !== false) {
                return true;
            }

            usleep(250_000);
        } while (microtime(true) < $deadline);

        return false;
    }
}
