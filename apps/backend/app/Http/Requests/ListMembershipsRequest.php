<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Tenancy\Role;
use Illuminate\Validation\Rule;

final class ListMembershipsRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return [
            'created_at' => 'memberships.created_at',
            // Owner first; a trusted constant expression, not user input.
            'role' => "CASE memberships.role WHEN 'owner' THEN 1 WHEN 'admin' THEN 2 WHEN 'editor' THEN 3 ELSE 4 END",
        ];
    }

    protected function defaultSort(): string
    {
        return 'created_at';
    }

    protected function idColumn(): string
    {
        return 'memberships.id';
    }

    protected function filterRules(): array
    {
        return ['role' => ['sometimes', 'string', Rule::enum(Role::class)]];
    }

    public function role(): ?Role
    {
        $role = $this->validated('role');

        return is_string($role) ? Role::from($role) : null;
    }

    public function filters(): array
    {
        return parent::filters() + ['role' => $this->role()?->value];
    }
}
