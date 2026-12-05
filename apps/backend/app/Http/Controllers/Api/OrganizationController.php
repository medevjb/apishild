<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListOrganizationsRequest;
use App\Http\Requests\ListRequest;
use App\Http\Resources\OrganizationResource;
use App\Http\Resources\PageResponse;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class OrganizationController extends Controller
{
    public function index(ListOrganizationsRequest $request, KeysetPaginator $paginator): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = $this->withCurrentUserRole(Organization::query()->visibleTo($user), $user);

        if (($q = $request->search()) !== null) {
            $pattern = ListRequest::likePattern($q);
            $query->where(static function (Builder $where) use ($pattern): void {
                $where->where('organizations.name', 'ilike', $pattern)
                    ->orWhere('organizations.slug', 'ilike', $pattern);
            });
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, OrganizationResource::class, $request);
    }

    public function show(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('view', $organization);

        /** @var User $user */
        $user = $request->user();

        /** @var Organization $withRole */
        $withRole = $this->withCurrentUserRole(Organization::query()->whereKey($organization->id), $user)->firstOrFail();

        return (new OrganizationResource($withRole))->response();
    }

    /**
     * @param  Builder<Organization>  $query
     * @return Builder<Organization>
     */
    private function withCurrentUserRole(Builder $query, User $user): Builder
    {
        return $query->select('organizations.*')->selectSub(
            Membership::query()
                ->select('role')
                ->whereColumn('memberships.organization_id', 'organizations.id')
                ->where('memberships.user_id', $user->id)
                ->limit(1),
            'current_user_role',
        );
    }
}
