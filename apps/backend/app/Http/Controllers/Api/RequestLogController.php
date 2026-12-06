<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Telemetry\TelemetryStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListRequestLogsRequest;
use App\Http\Resources\RequestLogResource;
use App\Http\Resources\Timestamp;
use App\Models\Environment;
use App\Models\RequestLog;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Request logs (openapi tag "Request logs", ADR-0017 §8). Rows come only from the telemetry
 * receiver; unmatched traffic is never stored (route_id NOT NULL), so it is never visible.
 */
final class RequestLogController extends Controller
{
    public function index(ListRequestLogsRequest $request, Environment $environment, KeysetPaginator $paginator, TelemetryStatus $telemetry): JsonResponse
    {
        Gate::authorize('view', $environment);

        $window = $request->window();
        $context = $request->windowContext();

        $query = RequestLog::query()
            ->where('request_logs.environment_id', $environment->id)
            ->where('request_logs.occurred_at', '>=', $context['from'])
            ->where('request_logs.occurred_at', '<', $context['to'])
            ->with(['route', 'service']);

        foreach (['route_id', 'service_id', 'consumer_id', 'request_id'] as $column) {
            if (($id = $request->uuidFilter($column)) !== null) {
                $query->where('request_logs.'.$column, $id);
            }
        }

        if (($status = $request->status()) !== null) {
            $query->where('request_logs.status', $status);
        }

        if (($class = $request->statusClass()) !== null) {
            $query->where('request_logs.status_class', $class);
        }

        if (($method = $request->loggedMethod()) !== null) {
            $query->where('request_logs.method', $method);
        }

        if (($minMs = $request->minDurationMs()) !== null) {
            $query->where('request_logs.duration_us', '>=', $minMs * 1000);
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters(), $context);

        return new JsonResponse([
            'data' => $page->items
                ->map(static fn (RequestLog $log): array => (new RequestLogResource($log))->toArray($request))
                ->values()
                ->all(),
            'meta' => $page->meta() + [
                'from' => Timestamp::format($window->from),
                'to' => Timestamp::format($window->to),
                'telemetry' => $telemetry->for($window),
            ],
        ]);
    }

    public function show(Request $request, RequestLog $requestLog): JsonResponse
    {
        Gate::authorize('view', $requestLog);

        $requestLog->load(['route', 'service']);

        return new JsonResponse(['data' => (new RequestLogResource($requestLog))->toArray($request)]);
    }
}
