<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\Publishing\ValidateConfiguration;
use App\Domain\Gateway\Spec\SpecDiff;
use App\Http\Controllers\Controller;
use App\Http\Errors\ApiException;
use App\Models\ConfigurationVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Structured diff between two versions of one environment (openapi diffConfigurationVersions).
 */
final class ConfigurationDiffController extends Controller
{
    /** One message for unknown, other-environment and other-tenant IDs (no oracle). */
    private const AGAINST_MESSAGE = 'The selected version is not a configuration version of this environment.';

    public function __invoke(Request $request, ConfigurationVersion $configuration): JsonResponse
    {
        Gate::authorize('view', $configuration);

        $request->validate(['against' => ['sometimes', 'string', 'max:64']]);
        $againstId = $request->query('against');

        if (is_string($againstId)) {
            $against = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $againstId) === 1
                ? ConfigurationVersion::query()->where('environment_id', $configuration->environment_id)->find(strtolower($againstId))
                : null;

            if ($against === null) {
                throw ApiException::fieldInvalid('against', self::AGAINST_MESSAGE);
            }
        } else {
            $against = ConfigurationVersion::query()
                ->where('environment_id', $configuration->environment_id)
                ->where('number', $configuration->number - 1)
                ->first();
        }

        $diff = SpecDiff::between($against?->spec, $configuration->spec);

        return new JsonResponse(['data' => [
            'from' => ValidateConfiguration::side($against?->id, $against?->number, $against?->digest),
            'to' => ValidateConfiguration::side($configuration->id, $configuration->number, $configuration->digest),
            'has_changes' => $diff['has_changes'],
            'digest_changed' => ($against->digest ?? Composer::EMPTY_FRAGMENT_DIGEST) !== $configuration->digest,
            'services' => $diff['services'],
            'routes' => $diff['routes'],
            'jwt_issuers' => $diff['jwt_issuers'],
            'policies' => $diff['policies'],
        ]]);
    }
}
