<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Publishing;

use App\Domain\Gateway\Spec\SpecBuilder;
use App\Models\ConfigurationDeployment;
use App\Models\Environment;
use App\Models\User;
use Closure;

/**
 * Publishes the environment's current draft (FR-10).
 */
final class PublishConfiguration
{
    public function __construct(
        private readonly VersionPublisher $publisher,
        private readonly SpecBuilder $specs,
    ) {}

    /**
     * @param  Closure(ConfigurationDeployment): void|null  $inTransaction
     */
    public function handle(User $actor, Environment $environment, ?string $note = null, ?Closure $inTransaction = null): ConfigurationDeployment
    {
        return $this->publisher->publish(
            $actor,
            $environment,
            fn (Environment $locked): array => $this->specs->fromDraft($locked),
            'publish',
            null,
            $note,
            $inTransaction,
        );
    }
}
