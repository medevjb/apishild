<?php

declare(strict_types=1);

namespace Tests\Support;

use Database\Seeders\DemoTenants;

/**
 * Fixture IDs for the two seeded demo tenants.
 */
final class Tenants
{
    public static function org(string $tenant): string
    {
        return DemoTenants::all()[$tenant]['organization']['id'];
    }

    public static function project(string $tenant): string
    {
        return DemoTenants::all()[$tenant]['project']['id'];
    }

    public static function environment(string $tenant, string $slug = 'dev'): string
    {
        return DemoTenants::all()[$tenant]['environments'][$slug]['id'];
    }

    public static function user(string $tenant, string $role): string
    {
        return DemoTenants::all()[$tenant]['users'][$role]['id'];
    }

    public static function membership(string $tenant, string $role): string
    {
        return DemoTenants::all()[$tenant]['users'][$role]['membership_id'];
    }

    public static function email(string $tenant, string $role): string
    {
        return DemoTenants::all()[$tenant]['users'][$role]['email'];
    }
}
