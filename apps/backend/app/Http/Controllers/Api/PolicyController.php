<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Policies\PolicyWriter;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreatePolicyRequest;
use App\Http\Requests\ListPoliciesRequest;
use App\Http\Requests\ListRequest;
use App\Http\Requests\UpdatePolicyRequest;
use App\Http\Resources\PageResponse;
use App\Http\Resources\PolicyResource;
use App\Models\Environment;
use App\Models\GatewayPolicy;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class PolicyController extends Controller
{
    public function index(ListPoliciesRequest $request, Environment $environment, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('view', $environment);

        $query = GatewayPolicy::query()
            ->where('policies.environment_id', $environment->id)
            ->withCount(PolicyResource::counts());

        if (($q = $request->search()) !== null) {
            $query->where('policies.name', 'ilike', ListRequest::likePattern($q));
        }

        if (($type = $request->type()) !== null) {
            $query->where('policies.type', $type);
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, PolicyResource::class, $request);
    }

    public function store(CreatePolicyRequest $request, PolicyWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $policy = $writer->create($user, $request->environment(), $request->payload());

        return (new PolicyResource($policy->loadCount(PolicyResource::counts())))
            ->response()
            ->setStatusCode(201)
            ->header('Location', '/api/v1/policies/'.$policy->id);
    }

    public function show(GatewayPolicy $policy): JsonResponse
    {
        Gate::authorize('view', $policy);

        return (new PolicyResource($policy->loadCount(PolicyResource::counts())))->response();
    }

    public function update(UpdatePolicyRequest $request, PolicyWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $policy = $writer->update($user, $request->policy(), $request->changes(), $request->expectedVersion());

        return (new PolicyResource($policy->loadCount(PolicyResource::counts())))->response();
    }

    public function destroy(Request $request, GatewayPolicy $policy, PolicyWriter $writer): Response
    {
        Gate::authorize('delete', $policy);

        /** @var User $user */
        $user = $request->user();

        $writer->delete($user, $policy);

        return response()->noContent();
    }
}
