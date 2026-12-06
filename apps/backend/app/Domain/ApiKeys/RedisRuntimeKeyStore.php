<?php

declare(strict_types=1);

namespace App\Domain\ApiKeys;

use Illuminate\Redis\Connections\PhpRedisConnection;
use RuntimeException;

/**
 * Writes key records through the prefix-less `runtime` connection (contract §13.5.3).
 * Raw commands are used so no client-side prefix or serializer can alter the key or value.
 */
final class RedisRuntimeKeyStore implements RuntimeKeyStore
{
    private const SCAN_COUNT = 500;

    public function __construct(private readonly PhpRedisConnection $redis) {}

    public function put(ApiKeyRecord $record): void
    {
        $result = $record->expiresAt === null
            ? $this->redis->executeRaw(['SET', $record->key, $record->value])
            : $this->redis->executeRaw(['SET', $record->key, $record->value, 'EXAT', (string) $record->expiresAt]);

        if ($result !== true && $result !== 'OK') {
            throw new RuntimeException('Redis SET of an API key record failed.');
        }
    }

    public function delete(string $key): void
    {
        $result = $this->redis->executeRaw(['DEL', $key]);

        if (! is_int($result)) {
            throw new RuntimeException('Redis DEL of an API key record failed.');
        }
    }

    public function keys(): iterable
    {
        $cursor = '0';

        do {
            $reply = $this->redis->executeRaw(['SCAN', $cursor, 'MATCH', ApiKeyRecord::KEY_PATTERN, 'COUNT', (string) self::SCAN_COUNT]);

            if (! is_array($reply) || count($reply) !== 2 || ! is_array($reply[1])) {
                throw new RuntimeException('Redis SCAN of API key records failed.');
            }

            $cursor = (string) $reply[0];

            foreach ($reply[1] as $key) {
                yield (string) $key;
            }
        } while ($cursor !== '0');
    }
}
