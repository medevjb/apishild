<?php

use Tests\Support\TestDatabaseGuard;

it('OPS-06 refuses SQLite', function () {
    TestDatabaseGuard::assertSafe('sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
})->throws(RuntimeException::class, 'PostgreSQL is required');

it('OPS-06 refuses a database whose name does not end in _test', function (string $name) {
    TestDatabaseGuard::assertSafe('pgsql', ['driver' => 'pgsql', 'database' => $name]);
})->with(['apishield', 'apishield_test_copy', 'production'])->throws(RuntimeException::class, 'does not end in "_test"');

it('OPS-06 accepts PostgreSQL with a _test database', function () {
    TestDatabaseGuard::assertSafe('pgsql', ['driver' => 'pgsql', 'database' => 'apishield_test']);
    expect(true)->toBeTrue();
});

it('OPS-06 refuses an unreachable Redis', function () {
    TestDatabaseGuard::assertRedisReachable(fn () => throw new RuntimeException('Connection refused'));
})->throws(RuntimeException::class, 'Redis is not reachable');
