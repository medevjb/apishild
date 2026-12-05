<?php

use App\Domain\Gateway\Publishing\Idempotency;
use App\Domain\Gateway\Publishing\PublishConfiguration;
use App\Domain\Gateway\Routing\CreateRoute;
use App\Domain\Tenancy\Role;
use App\Http\Errors\ApiException;
use App\Models\ConfigurationVersion;
use App\Models\Environment;
use App\Models\GatewayRoute;
use App\Models\IdempotencyKey;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| CFG-04 / CFG-12: route collisions and publish idempotency under real concurrency (two
| forked processes, two PostgreSQL connections, synchronised start). Data is committed and
| removed afterwards.
*/

beforeEach(function () {
    if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->fail('Gateway race tests require the pcntl and posix extensions.');
    }

    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->orgs = [];
    $this->users = [];
});

afterEach(function () {
    DB::reconnect();
    DB::transaction(function () {
        // Test cleanup only: guard triggers are disabled inside this transaction (transactional DDL).
        foreach (['audit_logs' => 'audit_logs_no_update_delete', 'configuration_versions' => 'configuration_versions_no_update_delete', 'configuration_deployments' => 'configuration_deployments_guard_update'] as $table => $trigger) {
            DB::statement("ALTER TABLE {$table} DISABLE TRIGGER {$trigger}");
        }
        DB::table('audit_logs')->whereIn('organization_id', $this->orgs)->delete();
        DB::table('idempotency_keys')->whereIn('organization_id', $this->orgs)->delete();
        DB::table('configuration_deployments')->whereIn('organization_id', $this->orgs)->delete();
        DB::table('configuration_versions')->whereIn('organization_id', $this->orgs)->delete();
        foreach (['audit_logs' => 'audit_logs_no_update_delete', 'configuration_versions' => 'configuration_versions_no_update_delete', 'configuration_deployments' => 'configuration_deployments_guard_update'] as $table => $trigger) {
            DB::statement("ALTER TABLE {$table} ENABLE TRIGGER {$trigger}");
        }
        foreach (['routes', 'upstream_targets', 'services', 'environments', 'projects', 'memberships'] as $table) {
            DB::table($table)->whereIn('organization_id', $this->orgs)->delete();
        }
        DB::table('organizations')->whereIn('id', $this->orgs)->delete();
        DB::table('users')->whereIn('id', $this->users)->delete();
    });
});

/**
 * @return array{int, string}
 */
function forkGatewayWorker(float $startAt, Closure $work): array
{
    $file = tempnam(sys_get_temp_dir(), 'gwrace');
    $pid = pcntl_fork();

    if ($pid === -1) {
        throw new RuntimeException('fork failed');
    }

    if ($pid === 0) {
        $result = 'error:unknown';
        try {
            DB::purge();
            DB::connection()->getPdo();
            while (microtime(true) < $startAt) {
                usleep(200);
            }
            $result = $work();
        } catch (ApiException $e) {
            $result = $e->errorCode;
        } catch (Throwable $e) {
            $result = 'error:'.get_class($e).':'.$e->getMessage();
        }
        file_put_contents($file, $result);
        posix_kill(getmypid(), SIGKILL);
    }

    return [$pid, $file];
}

/**
 * @return list<string>
 */
function runGatewayPair(Closure $a, Closure $b): array
{
    DB::disconnect();
    $startAt = microtime(true) + 0.15;
    $workers = [forkGatewayWorker($startAt, $a), forkGatewayWorker($startAt, $b)];

    $results = [];
    foreach ($workers as [$pid, $file]) {
        pcntl_waitpid($pid, $status);
        $results[] = (string) file_get_contents($file);
        @unlink($file);
    }
    DB::reconnect();
    sort($results);

    return $results;
}

/**
 * @return array{User, Environment, Service}
 */
function gatewayRaceTenant(object $test, int $i): array
{
    $org = Organization::query()->create(['name' => 'GW race '.$i, 'slug' => 'gw-'.Str::lower(Str::random(10))]);
    $user = User::query()->create(['name' => 'Editor', 'email' => Str::uuid7().'@race.test', 'password' => 'x']);
    $test->orgs[] = $org->id;
    $test->users[] = $user->id;
    Membership::query()->create(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => Role::Editor]);
    $project = Project::query()->create(['organization_id' => $org->id, 'name' => 'P', 'slug' => 'p']);
    $env = Environment::query()->create(['organization_id' => $org->id, 'project_id' => $project->id, 'name' => 'Dev', 'slug' => 'dev']);
    $service = Service::query()->create(['organization_id' => $org->id, 'environment_id' => $env->id, 'name' => 'S', 'protocol' => 'http1', 'connect_timeout_ms' => 2000, 'request_timeout_ms' => 15000]);
    $service->targets()->create(['organization_id' => $org->id, 'host' => 'upstream-rest-a', 'port' => 8080, 'weight' => 100]);

    return [$user, $env, $service];
}

it('CFG-04 two concurrent colliding route creates: exactly one wins, the other is route_conflict', function () {
    for ($i = 0; $i < 20; $i++) {
        [$user, $env, $service] = gatewayRaceTenant($this, $i);

        $create = fn (string $name, array $methods) => function () use ($user, $env, $service, $name, $methods): string {
            app(CreateRoute::class)->handle(User::query()->findOrFail($user->id), Environment::query()->findOrFail($env->id), [
                'name' => $name, 'description' => null, 'service_id' => $service->id, 'methods' => $methods,
                'path_match' => 'prefix', 'path' => '/api', 'priority' => 5, 'prefix_rewrite' => null,
            ]);

            return 'ok';
        };

        $results = runGatewayPair($create('a', ['GET', 'POST']), $create('b', ['POST', 'PUT']));

        expect($results)->toBe(['ok', 'route_conflict'], "iteration {$i}")
            ->and(GatewayRoute::query()->where('environment_id', $env->id)->count())->toBe(1);
    }
});

it('CFG-12 two concurrent publishes with the same Idempotency-Key create exactly one version', function () {
    for ($i = 0; $i < 10; $i++) {
        [$user, $env] = gatewayRaceTenant($this, 100 + $i);
        GatewayRoute::query()->create(['organization_id' => $env->organization_id, 'environment_id' => $env->id, 'service_id' => Service::query()->where('environment_id', $env->id)->value('id'), 'name' => 'r', 'methods' => ['GET'], 'path_match' => 'prefix', 'path' => '/x', 'priority' => 0]);

        $publish = fn () => function () use ($user, $env): string {
            $actor = User::query()->findOrFail($user->id);
            $environment = Environment::query()->findOrFail($env->id);
            $idempotency = app(Idempotency::class);
            $claim = $idempotency->claim($actor, $environment, 'configurations.publish', 'race-key', []);

            if (! $claim instanceof IdempotencyKey) {
                return 'replayed';
            }

            app(PublishConfiguration::class)->handle($actor, $environment, null, fn ($d) => $idempotency->complete($claim, 202, ['data' => ['id' => $d->id]]));

            return 'ok';
        };

        $results = runGatewayPair($publish(), $publish());

        $other = array_values(array_diff($results, ['ok']));
        expect(array_count_values($results)['ok'] ?? 0)->toBe(1, "iteration {$i}: ".implode(',', $results))
            ->and($other[0] ?? null)->toBeIn(['idempotency_key_in_flight', 'replayed'], "iteration {$i}: ".implode(',', $results))
            ->and(ConfigurationVersion::query()->where('environment_id', $env->id)->count())->toBe(1);
    }
});
