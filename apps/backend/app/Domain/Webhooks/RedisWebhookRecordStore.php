<?php

declare(strict_types=1);

namespace App\Domain\Webhooks;

use Illuminate\Redis\Connections\PhpRedisConnection;
use RuntimeException;

/**
 * Writes webhook secret records through the prefix-less `runtime` connection (contract
 * §13.5.3, §16.5; 500 ms timeouts). Raw commands are used so no client-side prefix or
 * serializer can alter the key or value.
 */
final class RedisWebhookRecordStore implements WebhookRecordStore
{
    private const SCAN_COUNT = 500;

    public function __construct(private readonly PhpRedisConnection $redis) {}

    public function put(WebhookSecretRecord $record): void
    {
        $result = $this->redis->executeRaw(['SET', $record->key, $record->value]);

        if ($result !== true && $result !== 'OK') {
            throw new RuntimeException('Redis SET of a webhook secret record failed.');
        }
    }

    public function delete(string $key): void
    {
        $result = $this->redis->executeRaw(['DEL', $key]);

        if (! is_int($result)) {
            throw new RuntimeException('Redis DEL of a webhook secret record failed.');
        }
    }

    public function keys(): iterable
    {
        $cursor = '0';

        do {
            $reply = $this->redis->executeRaw(['SCAN', $cursor, 'MATCH', WebhookSecretRecord::KEY_PATTERN, 'COUNT', (string) self::SCAN_COUNT]);

            if (! is_array($reply) || count($reply) !== 2 || ! is_array($reply[1])) {
                throw new RuntimeException('Redis SCAN of webhook secret records failed.');
            }

            $cursor = (string) $reply[0];

            foreach ($reply[1] as $key) {
                yield (string) $key;
            }
        } while ($cursor !== '0');
    }
}
