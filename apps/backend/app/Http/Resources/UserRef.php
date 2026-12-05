<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * openapi `UserRef`: `{id, name}` of an actor who is (still) a member of the
 * resource's organization; `null` for system actions or users no longer visible.
 */
final class UserRef
{
    /**
     * Eager-load constraint: only users with a membership in the organization.
     *
     * @return Closure(Relation<User, *, *>): void
     */
    public static function visibleIn(string $organizationId): Closure
    {
        return static function (Relation $query) use ($organizationId): void {
            $query->whereHas('memberships', static function (Builder $memberships) use ($organizationId): void {
                $memberships->where('organization_id', $organizationId);
            });
        };
    }

    /**
     * @return array{id: string, name: string}|null
     */
    public static function of(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => $user->name];
    }
}
