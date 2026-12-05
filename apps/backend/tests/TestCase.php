<?php

namespace Tests;

use App\Jobs\ReconcileGateway;
use App\Jobs\RecordGatewayHeartbeat;
use App\Jobs\RecoverGateway;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\Gateway\GatewayFakes;
use Tests\Support\TestDatabaseGuard;

abstract class TestCase extends BaseTestCase
{
    private static bool $environmentVerified = false;

    /**
     * Gateway doubles (fake Envoy admin + DNS, private temp config dir). Live gateway
     * tests (tests/Gateway) turn this off and use the production bindings.
     */
    protected bool $fakeGateway = true;

    protected ?GatewayFakes $gateway = null;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->fakeGateway) {
            $this->gateway = GatewayFakes::install($this->app);
            // Publishing enqueues the reconciler after commit; tests run it explicitly.
            Queue::fake([ReconcileGateway::class, RecoverGateway::class, RecordGatewayHeartbeat::class]);
        }
    }

    protected function tearDown(): void
    {
        $this->gateway?->remove();
        $this->gateway = null;

        parent::tearDown();
    }

    public function gateway(): GatewayFakes
    {
        if ($this->gateway === null) {
            throw new RuntimeException('Gateway fakes are not installed for this test.');
        }

        return $this->gateway;
    }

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
