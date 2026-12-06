<?php

declare(strict_types=1);

namespace Tests\Support\ApiKeys;

use App\Domain\ApiKeys\ApiKeyRecord;
use App\Domain\ApiKeys\RuntimeKeyStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * Test access to the prefix-less runtime Redis database (REDIS_RUNTIME_DB, 14 in
 * phpunit.xml) and a store that fails on demand (Redis outage).
 */
final class RuntimeRedis
{
    public static function connection(): PhpRedisConnection
    {
        /** @var PhpRedisConnection */
        return Redis::connection('runtime');
    }

    public static function flush(): void
    {
        self::connection()->executeRaw(['FLUSHDB']);
    }

    public static function get(string $key): ?string
    {
        $value = self::connection()->executeRaw(['GET', $key]);

        return is_string($value) ? $value : null;
    }

    public static function ttl(string $key): int
    {
        return (int) self::connection()->executeRaw(['TTL', $key]);
    }

    public static function expireTime(string $key): int
    {
        return (int) self::connection()->executeRaw(['EXPIRETIME', $key]);
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        /** @var list<string> $keys */
        $keys = self::connection()->executeRaw(['KEYS', '*']);
        sort($keys);

        return $keys;
    }

    public static function set(string $key, string $value): void
    {
        self::connection()->executeRaw(['SET', $key, $value]);
    }

    /**
     * Installs a store whose every call throws (the synchronous write fails).
     */
    public static function outage(): void
    {
        app()->instance(RuntimeKeyStore::class, new class implements RuntimeKeyStore
        {
            public function put(ApiKeyRecord $record): void
            {
                throw new RuntimeException('redis down');
            }

            public function delete(string $key): void
            {
                throw new RuntimeException('redis down');
            }

            public function keys(): iterable
            {
                throw new RuntimeException('redis down');
            }
        });
    }
}
