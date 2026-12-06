<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Publishing;

use App\Domain\Audit\AuditLogger;
use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\GatewayState;
use App\Domain\Gateway\Spec\ConfigurationProblem;
use App\Domain\Gateway\Spec\ConfigurationValidator;
use App\Domain\Gateway\Spec\Limits;
use App\Domain\Gateway\Spec\Spec;
use App\Http\Errors\ApiException;
use App\Jobs\ReconcileGateway;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use App\Models\Environment;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\ConnectionInterface;

/**
 * The shared publish/rollback path (openapi publishConfiguration): in one transaction
 * under the environment publish lock, validate, render, create the immutable version and
 * a `queued` deployment, and write the audit row; then enqueue the reconciler after
 * commit.
 *
 * @phpstan-import-type SpecArray from Spec
 */
final class VersionPublisher
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly ConfigurationValidator $validator,
        private readonly FragmentRenderer $renderer,
        private readonly GatewayState $state,
    ) {}

    /**
     * @param  User|null  $actor  null = system (the renderer upgrade, GATEWAY_CONTRACT §13.12)
     * @param  Closure(Environment): array<mixed>  $specFor  builds the candidate spec inside the transaction
     * @param  Closure(ConfigurationDeployment): void|null  $inTransaction  e.g. completing the idempotency key
     */
    public function publish(
        ?User $actor,
        Environment $environment,
        Closure $specFor,
        string $source,
        ?string $rolledBackFromVersionId,
        ?string $note,
        ?Closure $inTransaction = null,
    ): ConfigurationDeployment {
        /** @var ConfigurationDeployment $deployment */
        $deployment = $this->db->transaction(function () use ($actor, $environment, $specFor, $source, $rolledBackFromVersionId, $note, $inTransaction): ConfigurationDeployment {
            AdvisoryLock::environmentPublish($this->db, $environment->id);
            // A consistent draft snapshot: no service/route write interleaves.
            AdvisoryLock::environmentRoutes($this->db, $environment->id);

            /** @var Environment $locked */
            $locked = Environment::query()->whereKey($environment->id)->sharedLock()->firstOrFail();

            $spec = $specFor($locked);
            $problems = $this->validator->validate($spec);

            if ($problems !== []) {
                throw ApiException::configurationInvalid(array_map(static fn (ConfigurationProblem $p): array => $p->toArray(), $problems));
            }

            /** @var SpecArray $spec */
            $fragment = $this->renderer->render($spec);

            if ($fragment->size() > Limits::FRAGMENT_BYTES) {
                throw ApiException::limitExceeded('fragment_bytes', Limits::FRAGMENT_BYTES);
            }

            $effective = $this->state->effectiveVersion($locked->id);

            if ($effective !== null ? $effective->digest === $fragment->digest : $fragment->digest === Composer::EMPTY_FRAGMENT_DIGEST) {
                throw ApiException::noChanges($effective?->id);
            }

            $number = (int) ConfigurationVersion::query()->where('environment_id', $locked->id)->max('number') + 1;
            $previousApplied = $this->state->currentAppliedDeployment($locked->id);

            $version = ConfigurationVersion::query()->create([
                'organization_id' => $locked->organization_id,
                'environment_id' => $locked->id,
                'number' => $number,
                'source' => $source,
                'rolled_back_from_version_id' => $rolledBackFromVersionId,
                'spec' => $spec,
                'fragment' => $fragment->bytes,
                'digest' => $fragment->digest,
                'renderer_version' => $this->renderer->version(),
                'note' => $note,
                'created_by_user_id' => $actor?->id,
            ]);

            $now = CarbonImmutable::now('UTC');
            $deployment = new ConfigurationDeployment([
                'organization_id' => $locked->organization_id,
                'environment_id' => $locked->id,
                'configuration_version_id' => $version->id,
                'kind' => $source,
                'state' => 'queued',
                'previous_applied_version_id' => $previousApplied?->configuration_version_id,
                'requested_by_user_id' => $actor?->id,
                'queued_at' => $now,
            ]);
            $deployment->save();
            $deployment->refresh();

            $after = [
                'id' => $version->id,
                'number' => $version->number,
                'digest' => $version->digest,
                'source' => $source,
                'deployment_id' => $deployment->id,
                'note' => $note,
            ];

            if ($rolledBackFromVersionId !== null) {
                $after['rolled_back_from_version_id'] = $rolledBackFromVersionId;
            }

            $this->audit->record(
                action: $source === 'rollback' ? 'configuration.rolled_back' : 'configuration.published',
                resourceType: 'configuration_version',
                resourceId: $version->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                environmentId: $locked->id,
                after: $after,
            );

            if ($inTransaction !== null) {
                $inTransaction($deployment);
            }

            return $deployment;
        });

        dispatch(new ReconcileGateway)->afterCommit();

        return $deployment;
    }
}
