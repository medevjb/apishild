<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Publishing;

use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\GatewayState;
use App\Domain\Gateway\Rendering\RendererInvariantViolated;
use App\Domain\Gateway\Spec\ConfigurationProblem;
use App\Domain\Gateway\Spec\ConfigurationValidator;
use App\Domain\Gateway\Spec\Limits;
use App\Domain\Gateway\Spec\Spec;
use App\Domain\Gateway\Spec\SpecBuilder;
use App\Domain\Gateway\Spec\SpecDiff;
use App\Models\Environment;
use Throwable;

/**
 * Validates the draft without side effects (openapi validateConfiguration): full domain
 * validation with live DNS, render, and a diff against the effective version.
 *
 * @phpstan-import-type SpecArray from Spec
 */
final class ValidateConfiguration
{
    public function __construct(
        private readonly SpecBuilder $specs,
        private readonly ConfigurationValidator $validator,
        private readonly FragmentRenderer $renderer,
        private readonly GatewayState $state,
    ) {}

    /**
     * @return array<string, mixed> openapi ConfigurationValidation
     */
    public function handle(Environment $environment): array
    {
        $spec = $this->specs->fromDraft($environment);
        $problems = $this->validator->validate($spec);

        $rendered = null;

        try {
            $rendered = $this->renderer->render($spec);
        } catch (RendererInvariantViolated $e) {
            throw $e;   // a renderer bug: 500, never a "valid" answer (CFG-16)
        } catch (Throwable) {
            // Unrenderable drafts (e.g. a dangling reference) are already reported as problems.
        }

        if ($rendered !== null && $rendered->size() > Limits::FRAGMENT_BYTES) {
            $problems = ConfigurationProblem::sort([...$problems, new ConfigurationProblem(
                'limit_exceeded',
                'The rendered configuration exceeds '.Limits::FRAGMENT_BYTES.' bytes.',
                'environment',
                $environment->id,
                'fragment',
            )]);
        }

        $valid = $problems === [];
        $effective = $this->state->effectiveVersion($environment->id);
        $fromDigest = $effective->digest ?? Composer::EMPTY_FRAGMENT_DIGEST;
        $diff = SpecDiff::between($effective?->spec, $spec);

        return [
            'valid' => $valid,
            'gateway_hostname' => $environment->gatewayHostname(),
            'digest' => $valid ? $rendered?->digest : null,
            'fragment_size_bytes' => $valid ? $rendered?->size() : null,
            'problems' => array_map(static fn (ConfigurationProblem $p): array => $p->toArray(), $problems),
            'against' => self::side($effective?->id, $effective?->number, $effective?->digest),
            'diff' => [
                'from' => self::side($effective?->id, $effective?->number, $effective?->digest),
                'to' => self::side(null, null, $valid ? $rendered?->digest : null),
                'has_changes' => $diff['has_changes'],
                'digest_changed' => $rendered !== null ? $rendered->digest !== $fromDigest : $diff['has_changes'],
                'services' => $diff['services'],
                'routes' => $diff['routes'],
                'jwt_issuers' => $diff['jwt_issuers'],
                'policies' => $diff['policies'],
            ],
        ];
    }

    /**
     * @return array{configuration_version_id: string|null, number: int|null, digest: string|null}
     */
    public static function side(?string $id, ?int $number, ?string $digest): array
    {
        return ['configuration_version_id' => $id, 'number' => $number, 'digest' => $digest];
    }
}
