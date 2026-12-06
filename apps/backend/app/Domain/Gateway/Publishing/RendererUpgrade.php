<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Publishing;

use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\GatewayState;
use App\Domain\Gateway\Spec\Spec;
use App\Http\Errors\ApiException;
use App\Models\Environment;

/**
 * One-time renderer upgrade (GATEWAY_CONTRACT §13.12, UPG-01). For every environment whose
 * current applied version was rendered by an older renderer, publish its spec again
 * (upgraded to the current schema, rendered by the current renderer) as a system version
 * with a queued deployment. Idempotent: an environment whose effective version (in-flight,
 * else applied) is already current is skipped, so a second run creates nothing. Draft
 * services and routes are never touched.
 */
final class RendererUpgrade
{
    public const NOTE = 'renderer upgrade to v2';

    public function __construct(
        private readonly VersionPublisher $publisher,
        private readonly GatewayState $state,
        private readonly FragmentRenderer $renderer,
    ) {}

    /**
     * @return array{upgraded: list<string>, skipped: int, failed: array<string, string>}
     */
    public function run(): array
    {
        $current = $this->renderer->version();
        $upgraded = [];
        $failed = [];
        $skipped = 0;

        foreach (Environment::query()->orderBy('id')->pluck('id') as $environmentId) {
            $environmentId = (string) $environmentId;
            $applied = $this->state->currentAppliedVersion($environmentId);
            $effective = $this->state->effectiveVersion($environmentId);

            if ($applied === null
                || $applied->renderer_version >= $current
                || $applied->digest === Composer::EMPTY_FRAGMENT_DIGEST
                || ($effective !== null && $effective->renderer_version >= $current)) {
                $skipped++;

                continue;
            }

            /** @var Environment $environment */
            $environment = Environment::query()->findOrFail($environmentId);
            $source = $applied;

            try {
                $deployment = $this->publisher->publish(
                    null,
                    $environment,
                    static function (Environment $locked) use ($source): array {
                        $spec = Spec::upgrade($source->spec);
                        $spec['environment'] = ['id' => $locked->id, 'hostname' => $locked->gatewayHostname()];

                        return $spec;
                    },
                    'publish',
                    null,
                    self::NOTE,
                );
                $upgraded[] = $deployment->configuration_version_id;
            } catch (ApiException $e) {
                // The environment keeps answering 503 (fail closed) until someone publishes.
                $failed[$environmentId] = $e->errorCode;
            }
        }

        return ['upgraded' => $upgraded, 'skipped' => $skipped, 'failed' => $failed];
    }
}
