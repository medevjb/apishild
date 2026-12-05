<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ConfigurationVersion;

/**
 * openapi `ConfigurationVersion` / `ConfigurationVersionDetail`. Requires `createdBy`
 * loaded through UserRef::visibleIn().
 */
final class ConfigurationVersionResource
{
    /**
     * @return array<string, mixed>
     */
    public static function summary(ConfigurationVersion $version, ?string $appliedVersionId): array
    {
        $spec = $version->spec;

        return [
            'id' => $version->id,
            'organization_id' => $version->organization_id,
            'environment_id' => $version->environment_id,
            'number' => $version->number,
            'digest' => $version->digest,
            'source' => $version->source,
            'rolled_back_from_version_id' => $version->rolled_back_from_version_id,
            'note' => $version->note,
            'renderer_version' => $version->renderer_version,
            'service_count' => is_array($spec['services'] ?? null) ? count($spec['services']) : 0,
            'route_count' => is_array($spec['routes'] ?? null) ? count($spec['routes']) : 0,
            'is_applied' => $appliedVersionId === $version->id,
            'created_by' => UserRef::of($version->createdBy),
            'created_at' => Timestamp::format($version->created_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(ConfigurationVersion $version, ?string $appliedVersionId): array
    {
        $fragment = json_decode($version->fragment, true, 512, JSON_THROW_ON_ERROR);

        return self::summary($version, $appliedVersionId) + [
            // Objects stay objects (an empty spec map must not collapse to a JSON list).
            'spec' => json_decode((string) json_encode($version->spec, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR),
            'fragment' => json_decode((string) json_encode($fragment, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR),
        ];
    }
}
