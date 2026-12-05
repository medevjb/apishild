<?php

namespace Database\Seeders;

/**
 * Deterministic demo fixtures: two isolated tenants, one user per role, one project with
 * dev and staging environments each (PRD FR-20, TEST_MATRIX TEN-12 / DEMO-01).
 * IDs are fixed, valid UUIDv7 literals so re-seeding yields identical rows.
 */
final class DemoTenants
{
    public const ROLES = ['owner', 'admin', 'editor', 'viewer'];

    /**
     * @return array<string, array{
     *     organization: array{id: string, name: string, slug: string},
     *     users: array<string, array{id: string, name: string, email: string, membership_id: string}>,
     *     project: array{id: string, name: string, slug: string, description: string},
     *     environments: array<string, array{id: string, name: string, slug: string}>
     * }>
     */
    public static function all(): array
    {
        return [
            'acme' => self::tenant('a', 'Acme', 'acme', 'acme.test', 'Storefront API', 'storefront'),
            'globex' => self::tenant('b', 'Globex', 'globex', 'globex.test', 'Payments API', 'payments'),
        ];
    }

    /**
     * @return array{
     *     organization: array{id: string, name: string, slug: string},
     *     users: array<string, array{id: string, name: string, email: string, membership_id: string}>,
     *     project: array{id: string, name: string, slug: string, description: string},
     *     environments: array<string, array{id: string, name: string, slug: string}>
     * }
     */
    private static function tenant(string $t, string $name, string $slug, string $domain, string $projectName, string $projectSlug): array
    {
        $users = [];

        foreach (self::ROLES as $i => $role) {
            $n = $i + 1;
            $users[$role] = [
                'id' => self::id($t, 2, $n),
                'name' => $name.' '.ucfirst($role),
                'email' => $role.'@'.$domain,
                'membership_id' => self::id($t, 3, $n),
            ];
        }

        return [
            'organization' => ['id' => self::id($t, 1, 1), 'name' => $name, 'slug' => $slug],
            'users' => $users,
            'project' => [
                'id' => self::id($t, 4, 1),
                'name' => $projectName,
                'slug' => $projectSlug,
                'description' => "Demo project for the {$name} tenant.",
            ],
            'environments' => [
                'dev' => ['id' => self::id($t, 5, 1), 'name' => 'Development', 'slug' => 'dev'],
                'staging' => ['id' => self::id($t, 5, 2), 'name' => 'Staging', 'slug' => 'staging'],
            ],
        ];
    }

    /**
     * UUIDv7 layout with a fixed timestamp (2024-12-05T00:00:00Z), version 7, variant 10.
     * Tenant, entity kind and sequence are encoded in the random part for readability.
     */
    private static function id(string $tenant, int $kind, int $sequence): string
    {
        return sprintf('01939440-a000-7%s%02d-8000-%012d', $tenant, $kind, $sequence);
    }
}
