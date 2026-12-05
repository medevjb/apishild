<?php

use App\Domain\Tenancy\ChangeMembershipRole;
use App\Domain\Tenancy\Role;
use App\Http\Errors\ApiException;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| RBAC-05: two remaining owners demote each other in parallel transactions on two real
| PostgreSQL connections (forked processes, synchronised start). At least one owner
| must remain every time. Data is committed (no RefreshDatabase) and removed afterwards.
*/

beforeEach(function () {
    if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->fail('RBAC-05 requires the pcntl and posix extensions.');
    }

    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->createdOrganizations = [];
    $this->createdUsers = [];
});

afterEach(function () {
    DB::reconnect();
    DB::transaction(function () {
        // Test cleanup only: the append-only trigger is disabled inside this transaction
        // (transactional DDL), so it is never observable as disabled by anyone else.
        DB::statement('ALTER TABLE audit_logs DISABLE TRIGGER audit_logs_no_update_delete');
        DB::table('audit_logs')->whereIn('organization_id', $this->createdOrganizations)->delete();
        DB::statement('ALTER TABLE audit_logs ENABLE TRIGGER audit_logs_no_update_delete');
        DB::table('memberships')->whereIn('organization_id', $this->createdOrganizations)->delete();
        DB::table('organizations')->whereIn('id', $this->createdOrganizations)->delete();
        DB::table('users')->whereIn('id', $this->createdUsers)->delete();
    });
});

/**
 * Runs $work in a forked child that starts at $startAt (microtime) and reports a string.
 *
 * @return array{int, string} [pid, result file]
 */
function forkWorker(float $startAt, Closure $work): array
{
    $file = tempnam(sys_get_temp_dir(), 'rbac05');
    $pid = pcntl_fork();

    if ($pid === -1) {
        throw new RuntimeException('fork failed');
    }

    if ($pid === 0) {
        $result = 'error:unknown';
        try {
            DB::purge(); // fresh connection in the child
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
        // Skip PHPUnit/Laravel shutdown handlers in the child.
        posix_kill(getmypid(), SIGKILL);
    }

    return [$pid, $file];
}

it('RBAC-05 two owners demoting each other concurrently always leave at least one owner', function () {
    $iterations = 50;
    $outcomes = [];

    for ($i = 0; $i < $iterations; $i++) {
        $org = Organization::query()->create(['name' => 'Race '.$i, 'slug' => 'race-'.Str::lower(Str::random(10))]);
        $alice = User::query()->create(['name' => 'Alice', 'email' => Str::uuid7().'@race.test', 'password' => 'x']);
        $bob = User::query()->create(['name' => 'Bob', 'email' => Str::uuid7().'@race.test', 'password' => 'x']);
        $this->createdOrganizations[] = $org->id;
        array_push($this->createdUsers, $alice->id, $bob->id);

        $aliceMembership = Membership::query()->create(['organization_id' => $org->id, 'user_id' => $alice->id, 'role' => Role::Owner]);
        $bobMembership = Membership::query()->create(['organization_id' => $org->id, 'user_id' => $bob->id, 'role' => Role::Owner]);

        // Never share a live connection with forked children.
        DB::disconnect();
        $startAt = microtime(true) + 0.15;

        $demote = fn (User $actor, Membership $target) => function () use ($actor, $target): string {
            app(ChangeMembershipRole::class)->handle(
                User::query()->findOrFail($actor->id),
                Membership::query()->findOrFail($target->id),
                Role::Admin,
                1,
            );

            return 'ok';
        };

        $workers = [
            forkWorker($startAt, $demote($alice, $bobMembership)),
            forkWorker($startAt, $demote($bob, $aliceMembership)),
        ];

        $results = [];
        foreach ($workers as [$pid, $file]) {
            pcntl_waitpid($pid, $status);
            $results[] = (string) file_get_contents($file);
            @unlink($file);
        }

        DB::reconnect();
        $owners = Membership::query()->where('organization_id', $org->id)->where('role', Role::Owner->value)->count();

        expect($owners)->toBe(1, "iteration {$i}: ".implode(', ', $results));
        sort($results);
        expect($results[1])->toBe('ok', "iteration {$i}: ".implode(', ', $results))
            ->and($results[0])->toBeIn(['forbidden', 'last_owner'], "iteration {$i}: ".implode(', ', $results));

        $outcomes[] = implode('+', $results);
    }

    expect($outcomes)->toHaveCount($iterations);
});
