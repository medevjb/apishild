<?php

namespace Database\Seeders;

use App\Domain\JwtIssuers\JwksNormalizer;
use App\Domain\Policies\PolicyConfig;
use App\Models\Consumer;
use App\Models\Environment;
use App\Models\GatewayPolicy;
use App\Models\GatewayRoute;
use App\Models\JwtIssuer;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Service;
use App\Models\UpstreamTarget;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Idempotent demo seed: two tenants (Acme, Globex) with fixed IDs. Refuses to run in
 * production. Seeded rows are not audited (no API actor); see apps/backend/README.md.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed demo data when APP_ENV=production.');
        }

        $password = config('apishield.demo_user_password');

        if (! is_string($password) || $password === '') {
            if (! app()->environment('local', 'testing')) {
                throw new RuntimeException('Set DEMO_USER_PASSWORD to seed demo users outside local/testing.');
            }

            $password = 'password';
        }

        DB::transaction(function () use ($password): void {
            foreach (DemoTenants::all() as $key => $tenant) {
                $organization = Organization::query()->updateOrCreate(
                    ['id' => $tenant['organization']['id']],
                    ['name' => $tenant['organization']['name'], 'slug' => $tenant['organization']['slug']],
                );

                foreach ($tenant['users'] as $role => $user) {
                    User::query()->updateOrCreate(
                        ['id' => $user['id']],
                        ['name' => $user['name'], 'email' => $user['email'], 'password' => $password],
                    );

                    Membership::query()->updateOrCreate(
                        ['id' => $user['membership_id']],
                        ['organization_id' => $organization->id, 'user_id' => $user['id'], 'role' => $role],
                    );
                }

                $project = Project::withTrashed()->updateOrCreate(
                    ['id' => $tenant['project']['id']],
                    [
                        'organization_id' => $organization->id,
                        'name' => $tenant['project']['name'],
                        'slug' => $tenant['project']['slug'],
                        'description' => $tenant['project']['description'],
                        'deleted_at' => null,
                    ],
                );

                foreach ($tenant['environments'] as $environment) {
                    Environment::withTrashed()->updateOrCreate(
                        ['id' => $environment['id']],
                        [
                            'organization_id' => $organization->id,
                            'project_id' => $project->id,
                            'name' => $environment['name'],
                            'slug' => $environment['slug'],
                            'deleted_at' => null,
                        ],
                    );
                }

                $this->seedGatewayDraft($organization->id, $tenant['environments']['dev']['id'], DemoTenants::gateway($key));
                $this->seedSecurity($organization->id, $tenant['environments']['dev']['id'], DemoTenants::security($key));
            }
        });
    }

    /**
     * Consumers (never keys), unattached policies and unattached JWT issuers; configs and
     * JWKS go through the same canonicalisation as the API.
     *
     * @param  array{consumers: list<array{id: string, name: string, description: string}>, policies: list<array{id: string, type: string, name: string, description: string, config: array<string, mixed>}>, jwt_issuers: list<array{id: string, name: string, description: string, issuer: string, audiences: list<string>, algorithms: list<string>, kid: string}>}  $security
     */
    private function seedSecurity(string $organizationId, string $environmentId, array $security): void
    {
        foreach ($security['consumers'] as $consumer) {
            Consumer::withTrashed()->updateOrCreate(
                ['id' => $consumer['id']],
                ['organization_id' => $organizationId, 'environment_id' => $environmentId, 'name' => $consumer['name'], 'description' => $consumer['description'], 'deleted_at' => null],
            );
        }

        foreach ($security['policies'] as $policy) {
            GatewayPolicy::withTrashed()->updateOrCreate(
                ['id' => $policy['id']],
                [
                    'organization_id' => $organizationId,
                    'environment_id' => $environmentId,
                    'type' => $policy['type'],
                    'name' => $policy['name'],
                    'description' => $policy['description'],
                    'config' => PolicyConfig::canonical($policy['type'], $policy['config']),
                    'deleted_at' => null,
                ],
            );
        }

        foreach ($security['jwt_issuers'] as $issuer) {
            $existing = JwtIssuer::withTrashed()->find($issuer['id']);
            $attributes = [
                'organization_id' => $organizationId,
                'environment_id' => $environmentId,
                'name' => $issuer['name'],
                'description' => $issuer['description'],
                'issuer' => $issuer['issuer'],
                'audiences' => $issuer['audiences'],
                'algorithms' => $issuer['algorithms'],
                'clock_skew_seconds' => 60,
                'jwks_source' => 'inline',
                'jwks_url' => null,
                'deleted_at' => null,
            ];

            if ($existing !== null) {
                // Re-seeding keeps the stored key: a new key would silently change the draft.
                $existing->forceFill($attributes)->save();

                continue;
            }

            $keys = JwksNormalizer::normalize(['keys' => [self::discardedEs256PublicJwk($issuer['kid'])]]);
            JwtIssuer::query()->create(['id' => $issuer['id']] + $attributes + [
                'jwks' => $keys['jwks'],
                'jwks_digest' => $keys['digest'],
                'jwks_key_count' => $keys['count'],
            ]);
        }
    }

    /**
     * A fresh P-256 public JWK whose private key exists only inside this call: it is never
     * exported, written or printed, and is freed on return. Nobody can sign for it.
     *
     * @return array<string, string>
     */
    private static function discardedEs256PublicJwk(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        unset($key);

        if (! is_array($details) || ! isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('Could not generate the demo issuer key (OpenSSL EC support is required).');
        }

        $coordinate = static fn (string $bytes): string => rtrim(strtr(base64_encode(str_pad($bytes, 32, "\0", STR_PAD_LEFT)), '+/', '-_'), '=');

        return [
            'kty' => 'EC',
            'crv' => 'P-256',
            'x' => $coordinate((string) $details['ec']['x']),
            'y' => $coordinate((string) $details['ec']['y']),
            'kid' => $kid,
            'alg' => 'ES256',
            'use' => 'sig',
        ];
    }

    /**
     * Draft services/targets/routes for the dev environment. Not published: the gateway
     * keeps serving nothing for this host until someone publishes (FR-20, Phase 2 brief).
     *
     * @param  array{services: list<array{id: string, name: string, description: string, targets: list<array{id: string, host: string, port: int, weight: int}>}>, routes: list<array{id: string, service_id: string, name: string, methods: list<string>, path_match: string, path: string, priority: int}>}  $gateway
     */
    private function seedGatewayDraft(string $organizationId, string $environmentId, array $gateway): void
    {
        foreach ($gateway['services'] as $service) {
            $model = Service::withTrashed()->updateOrCreate(
                ['id' => $service['id']],
                [
                    'organization_id' => $organizationId,
                    'environment_id' => $environmentId,
                    'name' => $service['name'],
                    'description' => $service['description'],
                    'protocol' => 'http1',
                    'connect_timeout_ms' => 2000,
                    'request_timeout_ms' => 15000,
                    'deleted_at' => null,
                ],
            );

            $ids = array_column($service['targets'], 'id');
            UpstreamTarget::query()->where('service_id', $model->id)->whereNotIn('id', $ids)->delete();

            foreach ($service['targets'] as $target) {
                UpstreamTarget::query()->updateOrCreate(
                    ['id' => $target['id']],
                    ['organization_id' => $organizationId, 'service_id' => $model->id] + array_diff_key($target, ['id' => true]),
                );
            }
        }

        foreach ($gateway['routes'] as $route) {
            GatewayRoute::withTrashed()->updateOrCreate(
                ['id' => $route['id']],
                [
                    'organization_id' => $organizationId,
                    'environment_id' => $environmentId,
                    'service_id' => $route['service_id'],
                    'name' => $route['name'],
                    'description' => null,
                    'methods' => $route['methods'],
                    'path_match' => $route['path_match'],
                    'path' => $route['path'],
                    'priority' => $route['priority'],
                    'prefix_rewrite' => null,
                    'deleted_at' => null,
                ],
            );
        }
    }
}
