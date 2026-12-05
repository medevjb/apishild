<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Gateway\Destinations\DestinationPolicy;
use App\Domain\Gateway\Destinations\DnsResolver;
use App\Domain\Gateway\Destinations\SystemDnsResolver;
use App\Domain\Gateway\Envoy\EnvoyAdmin;
use App\Domain\Gateway\Envoy\UnixSocketEnvoyAdmin;
use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\GatewayState;
use App\Domain\Gateway\Health\GatewayHeartbeat;
use App\Domain\Gateway\Health\NodeStatusProjector;
use App\Domain\Gateway\Reconciler\ConfigFiles;
use App\Domain\Gateway\Reconciler\FileTransition;
use App\Domain\Gateway\Reconciler\GatewayLock;
use App\Domain\Gateway\Rendering\EnvoyFragmentRenderer;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Phase 2 gateway wiring (GATEWAY_CONTRACT). Application code depends on interfaces;
 * the production bindings are the only implementations shipped in app/. There is no
 * configuration switch that selects a different renderer or admin client.
 */
class GatewayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FragmentRenderer::class, EnvoyFragmentRenderer::class);

        $this->app->singleton(DestinationPolicy::class, static fn (): DestinationPolicy => new DestinationPolicy(
            self::stringList(config('apishield.gateway.upstream_allowed_hosts')),
            (bool) config('apishield.gateway.upstream_allow_public', false),
        ));

        $this->app->bind(DnsResolver::class, static fn (): DnsResolver => new SystemDnsResolver(self::int('dns_timeout_seconds', 2)));

        $this->app->bind(EnvoyAdmin::class, static fn (): EnvoyAdmin => new UnixSocketEnvoyAdmin(
            self::string('admin_socket', '/var/run/apishield/envoy-admin.sock'),
            self::int('admin_timeout_seconds', 2),
        ));

        $this->app->bind(ConfigFiles::class, static fn (): ConfigFiles => new ConfigFiles(
            rtrim(self::string('config_dir', '/var/lib/apishield/envoy-config'), '/'),
        ));

        // One lock holder per resolution scope: the reconciler, its file transition and
        // recovery share the same instance within a job.
        $this->app->scoped(GatewayLock::class, static function (Application $app): GatewayLock {
            $store = config('apishield.gateway.lock_store');

            return new GatewayLock($app->make(CacheFactory::class), is_string($store) && $store !== '' ? $store : null);
        });

        $this->app->bind(FileTransition::class, static fn (Application $app): FileTransition => new FileTransition(
            $app->make(ConfigFiles::class),
            $app->make(EnvoyAdmin::class),
            $app->make(GatewayLock::class),
            self::int('observe_timeout_seconds', 15),
        ));

        $this->app->bind(GatewayHeartbeat::class, static fn (Application $app): GatewayHeartbeat => new GatewayHeartbeat(
            $app->make(EnvoyAdmin::class),
            self::string('node_id', 'apishield-gateway-1'),
            self::string('node_cluster', 'apishield-gateway'),
        ));

        $this->app->bind(NodeStatusProjector::class, static fn (Application $app): NodeStatusProjector => new NodeStatusProjector(
            $app->make(GatewayState::class),
            self::int('stale_seconds', 30),
        ));
    }

    public function boot(): void
    {
        // Refuse to boot with an invalid upstream allowlist (contract §9).
        $this->app->make(DestinationPolicy::class);
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    private static function string(string $key, string $default): string
    {
        $value = config('apishield.gateway.'.$key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private static function int(string $key, int $default): int
    {
        $value = config('apishield.gateway.'.$key);

        return is_numeric($value) ? (int) $value : $default;
    }
}
