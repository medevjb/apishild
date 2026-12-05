<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Envoy;

/**
 * Read-only access to the Envoy admin API (GATEWAY_CONTRACT §7, §11). The production
 * implementation talks HTTP over the unix socket; tests use an in-process double.
 * Only /stats and /server_info are used.
 */
interface EnvoyAdmin
{
    /**
     * CDS and RDS subscription stats.
     *
     * @throws EnvoyAdminUnavailable
     */
    public function subscriptionStats(): SubscriptionStats;

    /**
     * @throws EnvoyAdminUnavailable
     */
    public function serverInfo(): ServerInfo;
}
