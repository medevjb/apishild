<?php

declare(strict_types=1);

namespace Tests\Support\Gateway;

use App\Domain\Gateway\Destinations\DnsResolver;
use App\Domain\Gateway\Envoy\EnvoyAdmin;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\File;

/**
 * Installs the in-process gateway doubles for one test: a private temporary config
 * directory, the fake Envoy admin watching it and the fake DNS resolver. Production
 * classes (renderer, composer, lock, writer, state machine) stay real.
 */
final class GatewayFakes
{
    public function __construct(
        public readonly string $directory,
        public readonly FakeEnvoyAdmin $envoy,
        public readonly FakeDnsResolver $dns,
    ) {}

    public static function install(Application $app): self
    {
        $directory = sys_get_temp_dir().'/apishield-envoy-'.getmypid().'-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($directory, 0700);

        $app['config']->set('apishield.gateway.config_dir', $directory);

        $fakes = new self($directory, new FakeEnvoyAdmin($directory), new FakeDnsResolver);
        $app->instance(EnvoyAdmin::class, $fakes->envoy);
        $app->instance(DnsResolver::class, $fakes->dns);
        $app->instance(self::class, $fakes);

        return $fakes;
    }

    public function file(string $name): ?string
    {
        $path = $this->directory.'/'.$name;

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    public function remove(): void
    {
        File::deleteDirectory($this->directory);
    }
}
