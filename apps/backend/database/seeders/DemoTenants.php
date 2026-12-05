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

    /** Demo upstreams (examples/upstream), all listening on 8080 on the `upstreams` network. */
    public const UPSTREAM_PORT = 8080;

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
     * Phase 2 draft gateway config for a tenant's dev environment: services with targets and
     * routes. Seeded as a draft only, never published (publish through the API/dashboard).
     *
     * @return array{
     *     services: list<array{id: string, name: string, description: string, targets: list<array{id: string, host: string, port: int, weight: int}>}>,
     *     routes: list<array{id: string, service_id: string, name: string, methods: list<string>, path_match: string, path: string, priority: int}>
     * }
     */
    public static function gateway(string $tenant): array
    {
        $t = $tenant === 'acme' ? 'a' : 'b';
        $rest = self::id($t, 6, 1);
        $graphql = self::id($t, 6, 2);
        $webhook = self::id($t, 6, 3);

        return [
            'services' => [
                ['id' => $rest, 'name' => 'REST API', 'description' => 'Two REST upstream instances, weighted 3:1.', 'targets' => [
                    ['id' => self::id($t, 8, 1), 'host' => 'upstream-rest-a', 'port' => self::UPSTREAM_PORT, 'weight' => 75],
                    ['id' => self::id($t, 8, 2), 'host' => 'upstream-rest-b', 'port' => self::UPSTREAM_PORT, 'weight' => 25],
                ]],
                ['id' => $graphql, 'name' => 'GraphQL API', 'description' => 'GraphQL upstream.', 'targets' => [
                    ['id' => self::id($t, 8, 3), 'host' => 'upstream-graphql', 'port' => self::UPSTREAM_PORT, 'weight' => 100],
                ]],
                ['id' => $webhook, 'name' => 'Webhook receiver', 'description' => 'Webhook upstream.', 'targets' => [
                    ['id' => self::id($t, 8, 4), 'host' => 'upstream-webhook', 'port' => self::UPSTREAM_PORT, 'weight' => 100],
                ]],
            ],
            'routes' => [
                ['id' => self::id($t, 7, 1), 'service_id' => $rest, 'name' => 'REST v1', 'methods' => ['*'], 'path_match' => 'prefix', 'path' => '/v1', 'priority' => 0],
                ['id' => self::id($t, 7, 2), 'service_id' => $graphql, 'name' => 'GraphQL', 'methods' => ['POST'], 'path_match' => 'exact', 'path' => '/graphql', 'priority' => 0],
                ['id' => self::id($t, 7, 3), 'service_id' => $webhook, 'name' => 'Webhooks', 'methods' => ['POST'], 'path_match' => 'prefix', 'path' => '/webhooks', 'priority' => 0],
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
