<?php

use App\Domain\Tenancy\Role;

it('grants project and member management to owners and admins only', function () {
    expect(Role::Owner->canManageProjects())->toBeTrue()
        ->and(Role::Admin->canManageProjects())->toBeTrue()
        ->and(Role::Editor->canManageProjects())->toBeFalse()
        ->and(Role::Viewer->canManageProjects())->toBeFalse()
        ->and(Role::Owner->canManageMembers())->toBeTrue()
        ->and(Role::Admin->canManageMembers())->toBeTrue()
        ->and(Role::Editor->canManageMembers())->toBeFalse()
        ->and(Role::Viewer->canManageMembers())->toBeFalse();
});

it('ranks owner first for the role sort', function () {
    $sorted = Role::cases();
    usort($sorted, fn (Role $a, Role $b) => $a->rank() <=> $b->rank());

    expect(array_map(fn (Role $r) => $r->value, $sorted))->toBe(['owner', 'admin', 'editor', 'viewer']);
});
