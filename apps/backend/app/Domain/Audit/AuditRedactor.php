<?php

declare(strict_types=1);

namespace App\Domain\Audit;

/**
 * Allow-list redaction of audit before/after snapshots (ADR-0012). Only fields listed
 * for the resource type are kept; everything else (including any secret, token, hash or
 * key material) is dropped, never copied.
 */
final class AuditRedactor
{
    /** @var array<string, list<string>> */
    private const ALLOWED = [
        'organization' => ['id', 'name', 'slug', 'version', 'created_at', 'updated_at'],
        'membership' => ['id', 'organization_id', 'user_id', 'role', 'version', 'created_at', 'updated_at'],
        'project' => ['id', 'organization_id', 'name', 'slug', 'description', 'version', 'created_at', 'updated_at', 'deleted_at'],
        'environment' => ['id', 'organization_id', 'project_id', 'name', 'slug', 'description', 'version', 'created_at', 'updated_at', 'deleted_at'],
        'user' => ['id', 'name', 'email'],
        'session' => [],
    ];

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>|null
     */
    public function redact(string $resourceType, ?array $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }

        $allowed = self::ALLOWED[$resourceType] ?? [];

        return array_intersect_key($snapshot, array_flip($allowed));
    }
}
