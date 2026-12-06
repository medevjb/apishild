<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

/**
 * Organization roles (API.md §11).
 */
enum Role: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Editor = 'editor';
    case Viewer = 'viewer';

    /**
     * Owners and admins create, update and delete projects and environments.
     */
    public function canManageProjects(): bool
    {
        return $this === self::Owner || $this === self::Admin;
    }

    /**
     * Owners, admins and editors manage services and routes and publish/roll back
     * (API.md §11, Phase 2).
     */
    public function canEditGateway(): bool
    {
        return $this !== self::Viewer;
    }

    /**
     * Owners and admins may change roles and remove members (subject to target rules).
     */
    public function canManageMembers(): bool
    {
        return $this === self::Owner || $this === self::Admin;
    }

    /**
     * Owners and admins read the organization's audit log: it holds members' IP addresses,
     * user agents and membership changes (API.md §15.7, ADR-0017 §29).
     */
    public function canReadAuditLog(): bool
    {
        return $this === self::Owner || $this === self::Admin;
    }

    /**
     * Rank used for the `role` sort: owner first.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Owner => 1,
            self::Admin => 2,
            self::Editor => 3,
            self::Viewer => 4,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $role): string => $role->value, self::cases());
    }
}
