<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Gateway\Upstreams\CreateService;
use App\Domain\Gateway\Upstreams\DeleteService;
use App\Domain\Gateway\Upstreams\UpdateService;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateServiceRequest;
use App\Http\Requests\ListRequest;
use App\Http\Requests\ListServicesRequest;
use App\Http\Requests\UpdateServiceRequest;
use App\Http\Resources\PageResponse;
use App\Http\Resources\ServiceResource;
use App\Models\Environment;
use App\Models\Service;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class ServiceController extends Controller
{
    public function index(ListServicesRequest $request, Environment $environment, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('view', $environment);

        $query = Service::query()
            ->where('services.environment_id', $environment->id)
            ->with('targets')
            ->withCount('routes');

        if (($q = $request->search()) !== null) {
            $query->where('services.name', 'ilike', ListRequest::likePattern($q));
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, ServiceResource::class, $request);
    }

    public function store(CreateServiceRequest $request, CreateService $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $service = $action->handle($user, $request->environment(), $request->payload());

        return (new ServiceResource(self::fresh($service)))
            ->response()
            ->setStatusCode(201)
            ->header('Location', '/api/v1/services/'.$service->id);
    }

    public function show(Service $service): JsonResponse
    {
        Gate::authorize('view', $service);

        return (new ServiceResource(self::fresh($service)))->response();
    }

    public function update(UpdateServiceRequest $request, UpdateService $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $service = $action->handle($user, $request->service(), $request->changes(), $request->targets(), $request->expectedVersion());

        return (new ServiceResource(self::fresh($service)))->response();
    }

    public function destroy(Request $request, Service $service, DeleteService $action): Response
    {
        Gate::authorize('delete', $service);

        /** @var User $user */
        $user = $request->user();

        $action->handle($user, $service);

        return response()->noContent();
    }

    private static function fresh(Service $service): Service
    {
        return $service->load('targets')->loadCount('routes');
    }
}
