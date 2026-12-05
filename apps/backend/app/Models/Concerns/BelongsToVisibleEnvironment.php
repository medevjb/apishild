<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Environment;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Environment-owned rows are visible only when their environment is not deleted and
 * belongs to an organization the user is a member of. Route binding goes through this
 * scope, so other tenants' IDs are 404 (API.md §3).
 */
trait BelongsToVisibleEnvironment
{
    /**
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $table = $this->getTable();

        $query->whereIn($table.'.organization_id', Membership::query()
            ->select('organization_id')
            ->where('user_id', $user->id))
            ->whereIn($table.'.environment_id', Environment::query()->select('environments.id'));
    }
}
