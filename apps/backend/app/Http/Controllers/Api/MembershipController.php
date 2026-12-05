<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Tenancy\ChangeMembershipRole;
use App\Domain\Tenancy\RemoveMembership;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListMembershipsRequest;
use App\Http\Requests\ListRequest;
use App\Http\Requests\UpdateMembershipRequest;
use App\Http\Resources\MembershipResource;
use App\Http\Resources\PageResponse;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class MembershipController extends Controller
{
    public function index(ListMembershipsRequest $request, Organization $organization, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('viewMembers', $organization);

        $query = Membership::query()
            ->with('user')
            ->where('memberships.organization_id', $organization->id);

        if (($role = $request->role()) !== null) {
            $query->where('memberships.role', $role->value);
        }

        if (($q = $request->search()) !== null) {
            $pattern = ListRequest::likePattern($q);
            $query->whereIn('memberships.user_id', User::query()
                ->select('id')
                ->where(static function (Builder $where) use ($pattern): void {
                    $where->where('name', 'ilike', $pattern)->orWhere('email', 'ilike', $pattern);
                }));
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, MembershipResource::class, $request);
    }

    public function update(UpdateMembershipRequest $request, ChangeMembershipRole $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $membership = $action->handle($user, $request->membership(), $request->role(), $request->expectedVersion());
        $membership->load('user');

        return (new MembershipResource($membership))->response();
    }

    public function destroy(Request $request, Membership $membership, RemoveMembership $action): Response
    {
        Gate::authorize('delete', $membership);

        /** @var User $user */
        $user = $request->user();

        $action->handle($user, $membership);

        return response()->noContent();
    }
}
