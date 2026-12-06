<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Global (not tenant-owned) Envoy node status, upserted by the heartbeat
 * (DOMAIN_MODEL §5.7). Only exposed projected through an environment.
 *
 * @property string $id
 * @property string $node_id
 * @property string $cluster
 * @property string|null $envoy_version
 * @property string|null $server_state
 * @property string|null $cds_version
 * @property string|null $rds_version
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $last_attempt_at
 * @property string|null $last_error
 * @property int|null $als_logs_dropped
 * @property int|null $als_flush_failed
 * @property int|null $als_connect_fail
 * @property CarbonImmutable|null $als_last_loss_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class GatewayNode extends Model
{
    use HasUuids, UsesMicrosecondTimestamps;

    /** @var list<string> */
    protected $fillable = [
        'id', 'node_id', 'cluster', 'envoy_version', 'server_state', 'cds_version', 'rds_version',
        'last_seen_at', 'last_attempt_at', 'last_error', 'als_logs_dropped', 'als_flush_failed', 'als_connect_fail', 'als_last_loss_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'immutable_datetime',
            'last_attempt_at' => 'immutable_datetime',
            'als_logs_dropped' => 'integer',
            'als_flush_failed' => 'integer',
            'als_connect_fail' => 'integer',
            'als_last_loss_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Composition digest the node serves for both CDS and RDS, or null while they differ
     * (GATEWAY_CONTRACT §11).
     */
    public function appliedCompositionDigest(): ?string
    {
        if ($this->rds_version === null || $this->cds_version !== $this->rds_version) {
            return null;
        }

        return preg_match('/^[0-9a-f]{64}$/', $this->rds_version) === 1 ? $this->rds_version : null;
    }
}
