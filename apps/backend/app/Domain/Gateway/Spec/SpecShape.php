<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

use Illuminate\Support\Str;

/**
 * Structural check of a spec document (schema_version 2, DOMAIN_MODEL §6.10), applied
 * before a spec is stored or re-rendered. Version 1 specs must be upgraded first
 * (Spec::upgrade). Field grammar is checked by ConfigurationValidator; this only
 * guarantees the types the renderer relies on.
 */
final class SpecShape
{
    private const HEALTH_CHECK_KEYS = ['healthy_threshold', 'interval_seconds', 'path', 'timeout_ms', 'unhealthy_threshold'];

    private const RETRIES_KEYS = ['num_retries', 'per_try_timeout_ms'];

    /**
     * @param  array<mixed>  $spec
     */
    public static function isValid(array $spec): bool
    {
        if (($spec['schema_version'] ?? null) !== Spec::SCHEMA_VERSION
            || ! is_array($spec['environment'] ?? null)
            || ! self::uuid($spec['environment']['id'] ?? null)
            || ! is_string($spec['environment']['hostname'] ?? null)
            || ! self::list($spec['services'] ?? null)
            || ! self::list($spec['routes'] ?? null)
            || ! self::list($spec['jwt_issuers'] ?? null)
            || ! self::list($spec['policies'] ?? null)) {
            return false;
        }

        $ids = [];

        foreach ($spec['services'] as $service) {
            if (! is_array($service)
                || ! self::uuid($service['id'] ?? null)
                || ! is_string($service['name'] ?? null)
                || ! is_string($service['protocol'] ?? null)
                || ! is_int($service['connect_timeout_ms'] ?? null)
                || ! is_int($service['request_timeout_ms'] ?? null)
                || ! array_key_exists('health_check', $service)
                || ! self::object($service['health_check'], self::HEALTH_CHECK_KEYS, ['path'])
                || ! self::list($service['targets'] ?? null)) {
                return false;
            }

            foreach ($service['targets'] as $target) {
                if (! is_array($target) || ! is_string($target['host'] ?? null) || ! is_int($target['port'] ?? null) || ! is_int($target['weight'] ?? null)) {
                    return false;
                }
            }

            $ids[] = $service['id'];
        }

        foreach ($spec['routes'] as $route) {
            if (! is_array($route)
                || ! self::uuid($route['id'] ?? null)
                || ! is_string($route['name'] ?? null)
                || ! self::uuid($route['service_id'] ?? null)
                || ! self::strings($route['methods'] ?? null)
                || ! is_string($route['path_match'] ?? null)
                || ! is_string($route['path'] ?? null)
                || ! is_int($route['priority'] ?? null)
                || ! array_key_exists('prefix_rewrite', $route)
                || ($route['prefix_rewrite'] !== null && ! is_string($route['prefix_rewrite']))
                || ! is_string($route['auth'] ?? null)
                || ! array_key_exists('jwt_issuer_id', $route)
                || ($route['jwt_issuer_id'] !== null && ! self::uuid($route['jwt_issuer_id']))
                || ! self::list($route['policy_ids'] ?? null)
                || ! array_key_exists('retries', $route)
                || ! self::object($route['retries'], self::RETRIES_KEYS, [])) {
                return false;
            }

            foreach ($route['policy_ids'] as $policyId) {
                if (! self::uuid($policyId)) {
                    return false;
                }
            }

            $ids[] = $route['id'];
        }

        foreach ($spec['jwt_issuers'] as $issuer) {
            if (! is_array($issuer)
                || ! self::uuid($issuer['id'] ?? null)
                || ! is_string($issuer['name'] ?? null)
                || ! is_string($issuer['issuer'] ?? null)
                || ! self::strings($issuer['audiences'] ?? null)
                || ! self::strings($issuer['algorithms'] ?? null)
                || ! is_int($issuer['clock_skew_seconds'] ?? null)
                || ! is_array($issuer['jwks'] ?? null)
                || ! self::list($issuer['jwks']['keys'] ?? null)
                || ! is_string($issuer['jwks_digest'] ?? null)) {
                return false;
            }

            foreach ($issuer['jwks']['keys'] as $key) {
                if (! is_array($key) || array_is_list($key) || array_filter($key, static fn (mixed $v): bool => ! is_string($v)) !== []) {
                    return false;
                }
            }

            $ids[] = $issuer['id'];
        }

        foreach ($spec['policies'] as $policy) {
            if (! is_array($policy)
                || ! self::uuid($policy['id'] ?? null)
                || ! is_string($policy['name'] ?? null)
                || ! is_string($policy['type'] ?? null)
                || ! is_array($policy['config'] ?? null)) {
                return false;
            }

            $ids[] = $policy['id'];
        }

        return count($ids) === count(array_unique($ids));
    }

    private static function uuid(mixed $value): bool
    {
        return is_string($value) && Str::isUuid($value);
    }

    private static function list(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    private static function strings(mixed $value): bool
    {
        if (! self::list($value)) {
            return false;
        }

        /** @var list<mixed> $value */
        foreach ($value as $item) {
            if (! is_string($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * null, or an object with exactly $keys (sorted), integers except $stringKeys.
     *
     * @param  list<string>  $keys
     * @param  list<string>  $stringKeys
     */
    private static function object(mixed $value, array $keys, array $stringKeys): bool
    {
        if ($value === null) {
            return true;
        }

        if (! is_array($value)) {
            return false;
        }

        $actual = array_map('strval', array_keys($value));
        sort($actual, SORT_STRING);

        if ($actual !== $keys) {
            return false;
        }

        foreach ($value as $key => $item) {
            if (in_array($key, $stringKeys, true) ? ! is_string($item) : ! is_int($item)) {
                return false;
            }
        }

        return true;
    }
}
