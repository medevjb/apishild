<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\GatewayRoute;
use App\Models\RequestLog;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * openapi `RequestLog`. Path, user agent, jwt_sub, content types and response code details
 * are untrusted text returned as JSON strings (escaped by the encoder), never interpreted.
 * Eager-load `route` and `service` for lists.
 *
 * @property RequestLog $resource
 */
final class RequestLogResource extends JsonResource
{
    private const STATUS_CLASSES = [0 => 'none', 1 => '1xx', 2 => '2xx', 3 => '3xx', 4 => '4xx', 5 => '5xx'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $log = $this->resource;
        $route = $log->route;

        if (! $route instanceof GatewayRoute) {
            // Route rows are never hard-deleted and the receiver only writes known route ids.
            throw new LogicException('Request log without its route.');
        }

        return [
            'id' => $log->id,
            'organization_id' => $log->organization_id,
            'environment_id' => $log->environment_id,
            'route' => self::routeRef($route),
            'service' => self::serviceRef($log->service),
            'consumer_id' => $log->consumer_id,
            'jwt_sub' => $log->jwt_sub,
            'occurred_at' => Timestamp::format($log->occurred_at),
            'request_id' => $log->request_id,
            'method' => $log->method,
            'path' => $log->path,
            'path_truncated' => $log->path_truncated,
            'has_query' => $log->has_query,
            'status' => $log->status,
            'status_class' => self::statusClass($log->status_class),
            'duration_ms' => $log->duration_us / 1000,
            'request_bytes' => $log->request_bytes,
            'response_bytes' => $log->response_bytes,
            // 0 attempts is stored as NULL by the receiver; never expose 0 (openapi minimum 1).
            'upstream_attempts' => $log->upstream_attempts === null || $log->upstream_attempts < 1 ? null : $log->upstream_attempts,
            'response_flags' => $log->response_flags === '' ? [] : explode(',', $log->response_flags),
            'response_code_details' => $log->response_code_details,
            'user_agent' => $log->user_agent,
            'request_content_type' => $log->request_content_type,
            'response_content_type' => $log->response_content_type,
        ];
    }

    public static function statusClass(int $class): string
    {
        return self::STATUS_CLASSES[$class] ?? 'none';
    }

    /**
     * openapi `RouteRef`: the route as it is now (renamed or soft-deleted).
     *
     * @return array{id: string, name: string, path_match: string, path: string, deleted: bool}
     */
    public static function routeRef(GatewayRoute $route): array
    {
        return [
            'id' => $route->id,
            'name' => $route->name,
            'path_match' => $route->path_match,
            'path' => $route->path,
            'deleted' => $route->deleted_at !== null,
        ];
    }

    /**
     * openapi `ServiceRef`.
     *
     * @return array{id: string, name: string, deleted: bool}|null
     */
    public static function serviceRef(?Service $service): ?array
    {
        return $service === null ? null : ['id' => $service->id, 'name' => $service->name, 'deleted' => $service->deleted_at !== null];
    }
}
