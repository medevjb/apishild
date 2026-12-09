<?php

declare(strict_types=1);

namespace App\Domain\Webhooks;

/**
 * The gateway's runtime store for webhook secret records (Redis, GATEWAY_CONTRACT §16.5).
 * Every method throws on failure; callers decide whether to retry.
 */
interface WebhookRecordStore
{
    /**
     * Plain `SET key value` (no expiry).
     */
    public function put(WebhookSecretRecord $record): void;

    public function delete(string $key): void;

    /**
     * Every key matching `whsec:*` (SCAN, COUNT 500).
     *
     * @return iterable<string>
     */
    public function keys(): iterable;
}
