<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Gateway\Routing\CreateRoute;
use App\Domain\Gateway\Routing\DeleteRoute;
use App\Domain\Gateway\Routing\UpdateRoute;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateRouteRequest;
use App\Http\Requests\ListRequest;
use App\Http\Requests\ListRoutesRequest;
use App\Http\Requests\UpdateRouteRequest;
use App\Http\Resources\PageResponse;
use App\Http\Resources\RouteResource;
use App\Models\Environment;
use App\Models\GatewayRoute;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class RouteController extends Controller
{
    public function index(ListRoutesRequest $request, Environment $environment, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('view', $environment);

        $query = GatewayRoute::query()->where('routes.environment_id', $environment->id)->with('policyLinks');

        if (($serviceId = $request->serviceId()) !== null) {
            $query->where('routes.service_id', $serviceId);
        }

        if (($q = $request->search()) !== null) {
            $pattern = ListRequest::likePattern($q);
            $query->where(static function (Builder $where) use ($pattern): void {
                $where->where('routes.name', 'ilike', $pattern)->orWhere('routes.path', 'ilike', $pattern);
            });
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, RouteResource::class, $request);
    }

    public function store(CreateRouteRequest $request, CreateRoute $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $route = $action->handle($user, $request->environment(), $request->payload());

        return (new RouteResource($route))
            ->response()
            ->setStatusCode(201)
            ->header('Location', '/api/v1/routes/'.$route->id);
    }

    public function show(GatewayRoute $route): JsonResponse
    {
        Gate::authorize('view', $route);

        return (new RouteResource($route))->response();
    }

    public function update(UpdateRouteRequest $request, UpdateRoute $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $route = $action->handle($user, $request->gatewayRoute(), $request->changes(), $request->expectedVersion());

        return (new RouteResource($route))->response();
    }

    public function destroy(Request $request, GatewayRoute $route, DeleteRoute $action): Response
    {
        Gate::authorize('delete', $route);

        /** @var User $user */
        $user = $request->user();

        $action->handle($user, $route);

        return response()->noContent();
    }
}
