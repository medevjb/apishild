<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Environments\CreateEnvironment;
use App\Domain\Environments\DeleteEnvironment;
use App\Domain\Environments\UpdateEnvironment;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateEnvironmentRequest;
use App\Http\Requests\ListEnvironmentsRequest;
use App\Http\Requests\ListRequest;
use App\Http\Requests\UpdateEnvironmentRequest;
use App\Http\Resources\EnvironmentResource;
use App\Http\Resources\PageResponse;
use App\Models\Environment;
use App\Models\Project;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class EnvironmentController extends Controller
{
    public function index(ListEnvironmentsRequest $request, Project $project, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('view', $project);

        $query = Environment::query()->where('environments.project_id', $project->id)->with('project.organization');

        if (($q = $request->search()) !== null) {
            $pattern = ListRequest::likePattern($q);
            $query->where(static function (Builder $where) use ($pattern): void {
                $where->where('environments.name', 'ilike', $pattern)->orWhere('environments.slug', 'ilike', $pattern);
            });
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, EnvironmentResource::class, $request);
    }

    public function store(CreateEnvironmentRequest $request, CreateEnvironment $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $environment = $action->handle($user, $request->project(), $request->payload());

        return (new EnvironmentResource($environment))
            ->response()
            ->setStatusCode(201)
            ->header('Location', '/api/v1/environments/'.$environment->id);
    }

    public function show(Environment $environment): JsonResponse
    {
        Gate::authorize('view', $environment);

        return (new EnvironmentResource($environment))->response();
    }

    public function update(UpdateEnvironmentRequest $request, UpdateEnvironment $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $environment = $action->handle($user, $request->environment(), $request->changes(), $request->expectedVersion());

        return (new EnvironmentResource($environment))->response();
    }

    public function destroy(Request $request, Environment $environment, DeleteEnvironment $action): Response
    {
        Gate::authorize('delete', $environment);

        /** @var User $user */
        $user = $request->user();

        $action->handle($user, $environment);

        return response()->noContent();
    }
}
