<?php

use App\Domain\Auth\LoginUser;
use App\Http\Errors\ApiException;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
| Review P5-05: the login limiter must count before it checks. 20 forked processes send a
| wrong password for one email from one IP at the same instant, against the real Redis cache
| store (atomic INCR) and a real bcrypt hash (cost 12, so each check is slow and the
| check-then-act window is wide). At most 5 may reach the password check; the rest get 429
| (before the fix all 20 reached it).
| The user row is committed and removed afterwards, as are the limiter keys.
*/

beforeEach(function () {
    if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->fail('The login race test requires the pcntl and posix extensions.');
    }

    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    config(['cache.default' => 'redis']);
    app()->forgetInstance(RateLimiter::class);
    app()->forgetInstance('cache');
    app()->forgetInstance('cache.store');
    $this->raceEmail = 'race-'.Str::lower(Str::random(12)).'@login-race.test';
    $this->raceUser = null;
});

afterEach(function () {
    DB::reconnect();
    $limiter = app(RateLimiter::class);
    $limiter->clear(LoginUser::throttleKey($this->raceEmail, '10.20.30.40'));
    $limiter->clear(LoginUser::emailThrottleKey($this->raceEmail));

    if ($this->raceUser !== null) {
        DB::table('users')->where('id', $this->raceUser)->delete();
    }
});

/**
 * @return array{int, string} [pid, result file]
 */
function forkLoginAttempt(float $startAt, string $email): array
{
    $file = tempnam(sys_get_temp_dir(), 'p5login');
    $pid = pcntl_fork();

    if ($pid === -1) {
        throw new RuntimeException('fork failed');
    }

    if ($pid === 0) {
        $result = 'error:unknown';
        try {
            DB::purge();
            Redis::purge('cache');
            $request = Request::create('/api/v1/auth/login', 'POST', server: ['REMOTE_ADDR' => '10.20.30.40']);
            app()->instance('request', $request);
            while (microtime(true) < $startAt) {
                usleep(200);
            }
            app(LoginUser::class)->handle($request, $email, 'not-the-password', false);
            $result = 'ok';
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

it('P5-05 20 concurrent wrong-password logins for one email and IP: at most 5 are checked, the rest get 429', function () {
    $user = User::query()->create(['name' => 'Race', 'email' => $this->raceEmail, 'password' => 'placeholder']);
    $this->raceUser = $user->id;
    // A production-cost hash (the testing BCRYPT_ROUNDS is 4): each check takes ~200 ms.
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash('the-password', PASSWORD_BCRYPT, ['cost' => 12])]);

    DB::disconnect();
    Redis::purge('cache');
    $startAt = microtime(true) + 0.5;

    $workers = [];
    for ($i = 0; $i < 20; $i++) {
        $workers[] = forkLoginAttempt($startAt, $this->raceEmail);
    }

    $results = [];
    foreach ($workers as [$pid, $file]) {
        pcntl_waitpid($pid, $status);
        $results[] = (string) file_get_contents($file);
        @unlink($file);
    }

    // At most 5 reach the password check: each request first counts itself in the
    // (email, IP) bucket (max 5) and the email bucket (max 10). The two increments of one
    // request can interleave with others, so fewer than 5 may pass, never more.
    $counts = array_count_values($results) + ['invalid_credentials' => 0, 'rate_limited' => 0];
    expect(array_sum($counts))->toBe(20)
        ->and($counts['invalid_credentials'] + $counts['rate_limited'])->toBe(20, implode(', ', $results))
        ->and($counts['invalid_credentials'])->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(5);
});
