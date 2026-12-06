<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * openapi `AuditLogSummary` (lists) and `AuditLog` (detail, adds the redacted before/after
 * exactly as stored). Eager-load `actor` for lists.
 *
 * @property AuditLog $resource
 */
final class AuditLogResource extends JsonResource
{
    public bool $withSnapshots = false;

    public static function detail(AuditLog $log): self
    {
        $resource = new self($log);
        $resource->withSnapshots = true;

        return $resource;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $log = $this->resource;
        $actor = $log->actor;

        $data = [
            'id' => $log->id,
            'organization_id' => $log->organization_id,
            'environment_id' => $log->environment_id,
            'actor' => [
                'type' => $log->actor_type,
                'user' => $log->actor_type === 'user' && $actor instanceof User
                    ? ['id' => $actor->id, 'name' => $actor->name, 'email' => $actor->email]
                    : null,
            ],
            'action' => $log->action,
            'resource_type' => $log->resource_type,
            'resource_id' => $log->resource_id,
            'request_id' => $log->request_id,
            'ip_address' => $log->ip_address,
            'user_agent' => $log->user_agent,
            'occurred_at' => Timestamp::format($log->occurred_at),
        ];

        if ($this->withSnapshots) {
            // Stored JSON objects; an empty one must stay an object, not `[]`.
            $data['before'] = $log->before === [] ? new \stdClass : $log->before;
            $data['after'] = $log->after === [] ? new \stdClass : $log->after;
        }

        return $data;
    }
}
