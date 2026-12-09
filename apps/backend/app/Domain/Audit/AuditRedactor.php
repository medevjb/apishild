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
        // The import members appear only on openapi_import.applied rows (DOMAIN_MODEL §7.7).
        'environment' => ['id', 'organization_id', 'project_id', 'name', 'slug', 'description', 'version', 'created_at', 'updated_at', 'deleted_at', 'document_sha256', 'openapi_version', 'title', 'path_prefix', 'service_id', 'route_ids'],
        'service' => ['id', 'organization_id', 'environment_id', 'name', 'description', 'protocol', 'connect_timeout_ms', 'request_timeout_ms', 'targets', 'health_check', 'version', 'created_at', 'updated_at', 'deleted_at'],
        'route' => ['id', 'organization_id', 'environment_id', 'service_id', 'name', 'description', 'methods', 'path_match', 'path', 'priority', 'prefix_rewrite', 'auth', 'jwt_issuer_id', 'policy_ids', 'retries', 'version', 'created_at', 'updated_at', 'deleted_at', 'source', 'document_sha256'],
        'consumer' => ['id', 'organization_id', 'environment_id', 'name', 'description', 'version', 'created_at', 'updated_at', 'deleted_at'],
        // api_key rows carry only the documented members (DOMAIN_MODEL §6.11); never the
        // digest, pepper or raw key.
        'api_key' => ['consumer_id', 'prefix', 'name', 'expires_at', 'rotated_from_key_id', 'old_key_expires_at', 'old_key_revoked', 'revoked_reason'],
        // webhook_secret rows carry only the documented members (DOMAIN_MODEL §8.3); never
        // the secret, its ciphertext, a generated value or the Redis record.
        'webhook_secret' => ['id', 'policy_id', 'fingerprint', 'source', 'expires_at', 'previous_secret_id', 'previous_expires_at', 'revoked_reason'],
        'jwt_issuer' => ['id', 'organization_id', 'environment_id', 'name', 'description', 'issuer', 'audiences', 'algorithms', 'clock_skew_seconds', 'jwks_source', 'jwks_url', 'jwks_digest', 'jwks_key_count', 'version', 'created_at', 'updated_at', 'deleted_at'],
        'policy' => ['id', 'organization_id', 'environment_id', 'type', 'name', 'description', 'config', 'version', 'created_at', 'updated_at', 'deleted_at'],
        'configuration_version' => ['id', 'number', 'digest', 'source', 'deployment_id', 'note', 'rolled_back_from_version_id'],
        'configuration_deployment' => ['id', 'configuration_version_id', 'state', 'reason', 'rejected_resource', 'composition_digest', 'superseded_by_deployment_id'],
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
