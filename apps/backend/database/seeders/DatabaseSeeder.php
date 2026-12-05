<?php

namespace Database\Seeders;

use App\Models\Environment;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Project;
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
            foreach (DemoTenants::all() as $tenant) {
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
            }
        });
    }
}
