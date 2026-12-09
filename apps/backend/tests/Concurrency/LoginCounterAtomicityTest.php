<?php

use App\Domain\Auth\AtomicLoginCounter;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
| P5-05 follow-up: the login buckets' counter must never lose a hit. Laravel's
| RateLimiter::increment() can reset a fresh counter to 1 when concurrent first hits interleave
| (add → INCR → put), which let 6 of 20 forked logins through a limit of 5 in CI run
| 48231901636. AtomicLoginCounter is one Lua script on the Redis store; these tests prove it
| counts every concurrent hit exactly once and stays readable by RateLimiter.
*/

beforeEach(function () {
    if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->fail('The login counter race test requires the pcntl and posix extensions.');
    }

    config(['cache.default' => 'redis']);
    app()->forgetInstance(RateLimiter::class);
    app()->forgetInstance('cache');
    app()->forgetInstance('cache.store');
    $this->counterKey = 'login-counter-test:'.Str::lower(Str::random(16));
});

afterEach(function () {
    app(RateLimiter::class)->clear($this->counterKey);
});

it('counts hits in the same keys RateLimiter reads, with an expiry, and clears them', function () {
    $counter = app(AtomicLoginCounter::class);
    $limiter = app(RateLimiter::class);

    expect($counter->hit($this->counterKey, 60))->toBe(1)
        ->and($counter->hit($this->counterKey, 60))->toBe(2)
        ->and($counter->hit($this->counterKey, 60))->toBe(3)
        ->and((int) $limiter->attempts($this->counterKey))->toBe(3)
        ->and($limiter->tooManyAttempts($this->counterKey, 3))->toBeTrue()
        ->and($limiter->availableIn($this->counterKey))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(60);

    $limiter->clear($this->counterKey);

    expect((int) $limiter->attempts($this->counterKey))->toBe(0)
        ->and($counter->hit($this->counterKey, 60))->toBe(1);
});

it('gives 20 simultaneous first hits from forked processes the counts 1..20 exactly once each', function () {
    Redis::purge('cache');
    $startAt = microtime(true) + 0.5;
    $workers = [];

    for ($i = 0; $i < 20; $i++) {
        $file = tempnam(sys_get_temp_dir(), 'p5count');
        $pid = pcntl_fork();

        if ($pid === -1) {
            throw new RuntimeException('fork failed');
        }

        if ($pid === 0) {
            $result = 'error';
            try {
                Redis::purge('cache');
                app()->forgetInstance('cache');
                app()->forgetInstance('cache.store');
                while (microtime(true) < $startAt) {
                    usleep(200);
                }
                $result = (string) app(AtomicLoginCounter::class)->hit($this->counterKey, 60);
            } catch (Throwable $e) {
                $result = 'error:'.get_class($e).':'.$e->getMessage();
            }
            file_put_contents($file, $result);
            posix_kill(getmypid(), SIGKILL);
        }

        $workers[] = [$pid, $file];
    }

    $results = [];
    foreach ($workers as [$pid, $file]) {
        pcntl_waitpid($pid, $status);
        $results[] = (string) file_get_contents($file);
        @unlink($file);
    }

    sort($results, SORT_NUMERIC);

    expect($results)->toBe(array_map('strval', range(1, 20)))
        ->and((int) app(RateLimiter::class)->attempts($this->counterKey))->toBe(20);
});
