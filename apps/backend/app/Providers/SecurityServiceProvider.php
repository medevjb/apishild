<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\ApiKeys\ApiKeyPepper;
use App\Domain\ApiKeys\RedisRuntimeKeyStore;
use App\Domain\ApiKeys\RuntimeKeyStore;
use App\Domain\JwtIssuers\CurlJwksTransport;
use App\Domain\JwtIssuers\JwksHostResolver;
use App\Domain\JwtIssuers\JwksTransport;
use App\Domain\JwtIssuers\SystemJwksHostResolver;
use App\Domain\Webhooks\RedisWebhookRecordStore;
use App\Domain\Webhooks\WebhookRecordStore;
use App\Domain\Webhooks\WebhookSecretKey;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\ServiceProvider;

/**
 * Phase 3 wiring: API key pepper and runtime store (GATEWAY_CONTRACT §13.5) and the
 * SSRF-safe JWKS fetcher (DOMAIN_MODEL §6.3); Phase 6: the webhook secret key and record
 * store (§16.5, §16.6). Production bindings only; tests swap the interfaces in the
 * container.
 */
class SecurityServiceProvider extends ServiceProvider
{
    /**
     * Console commands that issue or sync keys or webhook secrets and therefore refuse to
     * boot without a valid pepper (KEY-09) and webhook secret key (§16.6). Other commands
     * (migrate, gateway:sync-files, …) never touch key material and must not depend on it.
     */
    private const PEPPER_COMMANDS = ['horizon', 'queue:work', 'queue:listen', 'schedule:run', 'schedule:work', 'api-keys:resync', 'webhook-secrets:resync', 'serve', 'octane:'];

    public function register(): void
    {
        $this->app->singleton(ApiKeyPepper::class, static fn (): ApiKeyPepper => ApiKeyPepper::fromConfig(config('apishield.api_keys.pepper')));

        $this->app->bind(RuntimeKeyStore::class, static function (Application $app): RuntimeKeyStore {
            $connection = config('apishield.api_keys.redis_connection');

            return new RedisRuntimeKeyStore($app->make(RedisManager::class)->connection(is_string($connection) ? $connection : 'runtime'));
        });

        $this->app->singleton(WebhookSecretKey::class, static fn (): WebhookSecretKey => WebhookSecretKey::fromConfig(config('apishield.webhooks.secret_key')));

        $this->app->bind(WebhookRecordStore::class, static function (Application $app): WebhookRecordStore {
            $connection = config('apishield.webhooks.redis_connection');

            return new RedisWebhookRecordStore($app->make(RedisManager::class)->connection(is_string($connection) ? $connection : 'runtime'));
        });

        $this->app->bind(JwksHostResolver::class, static fn (): JwksHostResolver => new SystemJwksHostResolver(2));
        $this->app->bind(JwksTransport::class, static fn (): JwksTransport => new CurlJwksTransport(2, 5));
    }

    public function boot(): void
    {
        if ($this->needsPepper()) {
            // Throws InvalidPepper / InvalidWebhookSecretKey: the process does not start
            // (no unpeppered or unencrypted fallback).
            $this->app->make(ApiKeyPepper::class);
            $this->app->make(WebhookSecretKey::class);
        }
    }

    private function needsPepper(): bool
    {
        if (! $this->app->runningInConsole()) {
            return true;
        }

        if ($this->app->runningUnitTests()) {
            return true;
        }

        $argv = $_SERVER['argv'] ?? [];
        $command = is_array($argv) && isset($argv[1]) && is_string($argv[1]) ? $argv[1] : '';

        foreach (self::PEPPER_COMMANDS as $prefix) {
            if ($command === $prefix || str_starts_with($command, $prefix.(str_ends_with($prefix, ':') ? '' : ':'))) {
                return true;
            }
        }

        return false;
    }
}
