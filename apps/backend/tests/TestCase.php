<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Redis\RedisManager;
use RuntimeException;
use Tests\Support\TestDatabaseGuard;

abstract class TestCase extends BaseTestCase
{
    private static bool $environmentVerified = false;

    /**
     * Verifies the environment before any trait (RefreshDatabase runs migrate:fresh)
     * touches the database. Aborts the whole run on failure (OPS-06).
     *
     * @return Application
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        if (! self::$environmentVerified) {
            try {
                /** @var string $default */
                $default = $app['config']->get('database.default');
                /** @var array<string, mixed> $connection */
                $connection = $app['config']->get("database.connections.{$default}", []);

                TestDatabaseGuard::assertSafe($default, $connection);

                /** @var RedisManager $redis */
                $redis = $app['redis'];
                TestDatabaseGuard::assertRedisReachable(static fn () => $redis->connection()->ping());
            } catch (RuntimeException $e) {
                fwrite(STDERR, PHP_EOL.$e->getMessage().PHP_EOL);
                exit(1);
            }

            self::$environmentVerified = true;
        }

        return $app;
    }
}
