<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListDeploymentsRequest;
use App\Http\Resources\DeploymentResource;
use App\Http\Resources\PageResponse;
use App\Http\Resources\UserRef;
use App\Models\ConfigurationDeployment;
use App\Models\Environment;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class DeploymentController extends Controller
{
    public function index(ListDeploymentsRequest $request, Environment $environment, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('view', $environment);

        $query = ConfigurationDeployment::query()
            ->where('configuration_deployments.environment_id', $environment->id)
            ->with(['configurationVersion:id,number', 'requestedBy' => UserRef::visibleIn($environment->organization_id)]);

        if (($state = $request->state()) !== null) {
            $query->where('configuration_deployments.state', $state);
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, DeploymentResource::class, $request);
    }

    public function show(ConfigurationDeployment $deployment): JsonResponse
    {
        Gate::authorize('view', $deployment);

        $response = (new DeploymentResource(DeploymentResource::load($deployment)))->response();

        if (! $deployment->isTerminal()) {
            $response->header('Retry-After', '1');
        }

        return $response;
    }
}
