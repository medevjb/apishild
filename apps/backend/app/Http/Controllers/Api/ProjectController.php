<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Projects\CreateProject;
use App\Domain\Projects\DeleteProject;
use App\Domain\Projects\UpdateProject;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateProjectRequest;
use App\Http\Requests\ListProjectsRequest;
use App\Http\Requests\ListRequest;
use App\Http\Requests\UpdateProjectRequest;
use App\Http\Resources\PageResponse;
use App\Http\Resources\ProjectResource;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class ProjectController extends Controller
{
    public function index(ListProjectsRequest $request, Organization $organization, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('view', $organization);

        $query = Project::query()->where('projects.organization_id', $organization->id);

        if (($q = $request->search()) !== null) {
            $pattern = ListRequest::likePattern($q);
            $query->where(static function (Builder $where) use ($pattern): void {
                $where->where('projects.name', 'ilike', $pattern)->orWhere('projects.slug', 'ilike', $pattern);
            });
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, ProjectResource::class, $request);
    }

    public function store(CreateProjectRequest $request, CreateProject $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $project = $action->handle($user, $request->organization(), $request->payload());

        return (new ProjectResource($project))
            ->response()
            ->setStatusCode(201)
            ->header('Location', '/api/v1/projects/'.$project->id);
    }

    public function show(Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        return (new ProjectResource($project))->response();
    }

    public function update(UpdateProjectRequest $request, UpdateProject $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $project = $action->handle($user, $request->project(), $request->changes(), $request->expectedVersion());

        return (new ProjectResource($project))->response();
    }

    public function destroy(Request $request, Project $project, DeleteProject $action): Response
    {
        Gate::authorize('delete', $project);

        /** @var User $user */
        $user = $request->user();

        $action->handle($user, $project);

        return response()->noContent();
    }
}
