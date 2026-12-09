<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;

/**
 * Atomic "count this attempt" for the login buckets (P5-05).
 *
 * Laravel's RateLimiter::increment() is add(key, 0) → INCR → "if add failed and INCR returned 1,
 * put(key, 1)". Under a burst of simultaneous first attempts that repair step can run after other
 * requests have already incremented and resets the counter, so more attempts than the limit reach
 * the password check (seen in CI run 48231901636: 6 of 20 forked logins passed a limit of 5).
 *
 * On the Redis store this runs one Lua script: INCR, and on the first hit set the expiry and the
 * RateLimiter's `:timer` key, all atomically. It writes the same keys RateLimiter uses, so
 * attempts(), availableIn() and clear() keep working. Other stores (the array store in unit
 * tests, which is single-process) and other Redis clients fall back to RateLimiter::hit().
 */
final class AtomicLoginCounter
{
    private const SCRIPT = <<<'LUA'
local c = redis.call('INCR', KEYS[1])
if c == 1 or redis.call('TTL', KEYS[1]) == -1 then
  redis.call('EXPIRE', KEYS[1], ARGV[1])
  redis.call('SET', KEYS[2], ARGV[2], 'EX', ARGV[1])
end
return c
LUA;

    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly CacheManager $cache,
    ) {}

    /**
     * Count one attempt and return the number of attempts in the current window.
     */
    public function hit(string $key, int $decaySeconds): int
    {
        // The same store the RateLimiter singleton was built with (CacheServiceProvider).
        /** @var string|null $limiterStore */
        $limiterStore = config('cache.limiter');
        $store = $this->cache->driver($limiterStore)->getStore();

        $connection = $store instanceof RedisStore ? $store->connection() : null;

        // phpredis is the configured client everywhere (compose, CI, config/database.php default).
        if (! $connection instanceof PhpRedisConnection) {
            return $this->limiter->hit($key, $decaySeconds);
        }

        $clean = $this->limiter->cleanRateLimiterKey($key);
        $prefix = $store->getPrefix();

        // Keys carry the store prefix; the connection adds its client prefix, as for RedisLock.
        return (int) $connection->eval(
            self::SCRIPT,
            2,
            $prefix.$clean,
            $prefix.$clean.':timer',
            $decaySeconds,
            time() + $decaySeconds,
        );
    }
}
