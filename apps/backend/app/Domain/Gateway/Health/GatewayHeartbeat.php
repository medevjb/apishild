<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Health;

use App\Domain\Gateway\Envoy\AccessLogStats;
use App\Domain\Gateway\Envoy\EnvoyAdmin;
use App\Domain\Gateway\Envoy\EnvoyAdminUnavailable;
use App\Models\GatewayNode;
use Carbon\CarbonImmutable;

/**
 * Upserts gateway_nodes from /server_info and the subscription stats (contract §11), plus
 * the access-log loss counters read by the same stats query (contract §14.8).
 * Not audited (high-frequency telemetry).
 */
final class GatewayHeartbeat
{
    public function __construct(
        private readonly EnvoyAdmin $admin,
        private readonly string $fallbackNodeId,
        private readonly string $fallbackCluster,
    ) {}

    public function record(): GatewayNode
    {
        $now = CarbonImmutable::now('UTC');

        try {
            $info = $this->admin->serverInfo();
            $stats = $this->admin->subscriptionStats();
        } catch (EnvoyAdminUnavailable $e) {
            $node = GatewayNode::query()->firstOrNew(['node_id' => $this->fallbackNodeId], ['cluster' => $this->fallbackCluster]);
            $node->forceFill(['last_attempt_at' => $now, 'last_error' => $e->kind])->save();

            return $node;
        }

        $nodeId = preg_match('/^[A-Za-z0-9._-]{1,128}$/', $info->nodeId) === 1 ? $info->nodeId : $this->fallbackNodeId;

        $node = GatewayNode::query()->firstOrNew(['node_id' => $nodeId]);
        $node->forceFill([
            'cluster' => mb_substr($info->cluster !== '' ? $info->cluster : $this->fallbackCluster, 0, 128),
            'envoy_version' => $info->version,
            'server_state' => $info->state,
            'cds_version' => self::version($stats->cds->versionText),
            'rds_version' => self::version($stats->rds->versionText),
            'last_seen_at' => $now,
            'last_attempt_at' => $now,
            'last_error' => null,
        ] + self::accessLogChanges($node, $stats->accessLog, $now))->save();

        return $node;
    }

    /**
     * Contract §14.8 (+ §14.6b): store the three loss counters; `als_last_loss_at = now` when either is higher than
     * the stored value (a never-observed counter counts as 0); a lower value means Envoy
     * restarted and only replaces the baseline; an absent counter leaves its column unchanged.
     *
     * @return array<string, int|CarbonImmutable>
     */
    private static function accessLogChanges(GatewayNode $node, AccessLogStats $stats, CarbonImmutable $now): array
    {
        $changes = [];
        $loss = false;

        foreach (['als_logs_dropped' => $stats->logsDropped, 'als_flush_failed' => $stats->flushFailed, 'als_connect_fail' => $stats->connectFail] as $column => $value) {
            if ($value === null) {
                continue;
            }

            $previous = $node->getAttribute($column);

            if ($value > (is_int($previous) ? $previous : 0)) {
                $loss = true;
            }

            $changes[$column] = $value;
        }

        if ($loss) {
            $changes['als_last_loss_at'] = $now;
        }

        return $changes;
    }

    private static function version(?string $value): ?string
    {
        return $value === null ? null : mb_substr($value, 0, 80);
    }
}
