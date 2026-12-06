<?php

declare(strict_types=1);

namespace App\Domain\ApiKeys;

/**
 * The gateway's runtime key store (Redis, GATEWAY_CONTRACT §13.5). Every method throws
 * on failure; callers decide whether to retry.
 */
interface RuntimeKeyStore
{
    /**
     * `SET key value`, or `SET key value EXAT expires_at` when the key expires.
     */
    public function put(ApiKeyRecord $record): void;

    public function delete(string $key): void;

    /**
     * Every key matching `apikey:*` (SCAN, COUNT 500).
     *
     * @return iterable<string>
     */
    public function keys(): iterable;
}
