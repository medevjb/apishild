<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Publishing;

use App\Domain\Gateway\Spec\Spec;
use App\Http\Errors\ApiException;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use App\Models\Environment;
use App\Models\User;
use Closure;
use Illuminate\Support\Str;

/**
 * Rolls back by copying a prior version's spec into a new version (source `rollback`),
 * re-validated with the current rules and re-rendered. History and the draft are never
 * changed (openapi rollbackConfiguration, CFG-12/13).
 */
final class RollbackConfiguration
{
    public const VERSION_MESSAGE = 'The selected configuration version is not a version of this environment.';

    public function __construct(private readonly VersionPublisher $publisher) {}

    /**
     * @param  Closure(ConfigurationDeployment): void|null  $inTransaction
     */
    public function handle(User $actor, Environment $environment, string $versionId, ?string $note = null, ?Closure $inTransaction = null): ConfigurationDeployment
    {
        // Identical message for unknown, other-environment and other-tenant IDs.
        $source = Str::isUuid($versionId)
            ? ConfigurationVersion::query()->whereKey($versionId)->where('environment_id', $environment->id)->first()
            : null;

        if ($source === null) {
            throw ApiException::fieldInvalid('configuration_version_id', self::VERSION_MESSAGE);
        }

        return $this->publisher->publish(
            $actor,
            $environment,
            static function (Environment $locked) use ($source): array {
                // schema_version 1 snapshots get the documented defaults and are rendered
                // with the current renderer (GATEWAY_CONTRACT §13.12 step 3).
                $spec = Spec::upgrade($source->spec);
                // The hostname is re-derived with the current rules; it cannot point elsewhere.
                $spec['environment'] = ['id' => $locked->id, 'hostname' => $locked->gatewayHostname()];

                return $spec;
            },
            'rollback',
            $source->id,
            $note,
            $inTransaction,
        );
    }
}
