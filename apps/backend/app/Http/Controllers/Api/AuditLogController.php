<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListAuditLogsRequest;
use App\Http\Resources\AuditLogResource;
use App\Http\Resources\PageResponse;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Audit read API (ADR-0017 §7, §29): owners and admins only. Reads are not audited.
 */
final class AuditLogController extends Controller
{
    public function index(ListAuditLogsRequest $request, Organization $organization, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('viewAuditLogs', $organization);

        $window = $request->window();
        $query = AuditLog::query()->where('audit_logs.organization_id', $organization->id)->with('actor');

        if ($window['from'] !== null) {
            $query->where('audit_logs.occurred_at', '>=', $window['from']);
        }

        if ($window['to'] !== null) {
            $query->where('audit_logs.occurred_at', '<', $window['to']);
        }

        foreach (['actor_user_id', 'resource_id', 'environment_id'] as $column) {
            if (($id = $request->uuidFilter($column)) !== null) {
                $query->where('audit_logs.'.$column, $id);
            }
        }

        foreach (['actor_type', 'resource_type'] as $column) {
            if (($value = $request->stringFilter($column)) !== null) {
                $query->where('audit_logs.'.$column, $value);
            }
        }

        if (($actions = $request->actions()) !== null) {
            $query->whereIn('audit_logs.action', $actions);
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, AuditLogResource::class, $request);
    }

    public function show(AuditLog $auditLog): JsonResponse
    {
        Gate::authorize('view', $auditLog);

        $auditLog->load('actor');

        return AuditLogResource::detail($auditLog)->response();
    }
}
