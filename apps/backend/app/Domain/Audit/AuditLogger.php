<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\RequestId;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use LogicException;

/**
 * Writes audit rows inside the caller's transaction so a change and its audit record
 * commit or roll back together (ADR-0012).
 */
class AuditLogger
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditRedactor $redactor,
        private readonly Request $request,
    ) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(
        string $action,
        string $resourceType,
        ?string $resourceId,
        ?User $actor,
        ?string $organizationId = null,
        ?string $environmentId = null,
        ?array $before = null,
        ?array $after = null,
    ): AuditLog {
        if ($this->db->transactionLevel() === 0) {
            throw new LogicException('Audit records must be written inside the transaction of the change they describe.');
        }

        // System actions (the reconciler) are not attributable to the HTTP request that
        // happens to run them (e.g. a sync queue in tests): no IP or user agent.
        $userAgent = $actor === null ? null : $this->request->userAgent();

        return AuditLog::query()->create([
            'organization_id' => $organizationId,
            'environment_id' => $environmentId,
            'actor_type' => $actor === null ? 'system' : 'user',
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'request_id' => RequestId::current(),
            'ip_address' => $actor === null ? null : $this->request->ip(),
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512),
            'before' => $this->redactor->redact($resourceType, $before),
            'after' => $this->redactor->redact($resourceType, $after),
            'occurred_at' => CarbonImmutable::now('UTC'),
        ]);
    }
}
