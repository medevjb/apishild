<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

use Illuminate\Support\Str;

/**
 * Structural check of a spec document (schema_version 1, DOMAIN_MODEL §5.5), applied
 * before a spec is stored or re-rendered. Field grammar is checked by
 * ConfigurationValidator; this only guarantees the types the renderer relies on.
 */
final class SpecShape
{
    /**
     * @param  array<mixed>  $spec
     */
    public static function isValid(array $spec): bool
    {
        if (($spec['schema_version'] ?? null) !== Spec::SCHEMA_VERSION
            || ! is_array($spec['environment'] ?? null)
            || ! self::uuid($spec['environment']['id'] ?? null)
            || ! is_string($spec['environment']['hostname'] ?? null)
            || ! is_array($spec['services'] ?? null) || ! array_is_list($spec['services'])
            || ! is_array($spec['routes'] ?? null) || ! array_is_list($spec['routes'])) {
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
                || ! is_array($service['targets'] ?? null) || ! array_is_list($service['targets'])) {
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
                || ! is_array($route['methods'] ?? null) || ! array_is_list($route['methods'])
                || ! is_string($route['path_match'] ?? null)
                || ! is_string($route['path'] ?? null)
                || ! is_int($route['priority'] ?? null)
                || ! array_key_exists('prefix_rewrite', $route)
                || ($route['prefix_rewrite'] !== null && ! is_string($route['prefix_rewrite']))) {
                return false;
            }

            foreach ($route['methods'] as $method) {
                if (! is_string($method)) {
                    return false;
                }
            }

            $ids[] = $route['id'];
        }

        return count($ids) === count(array_unique($ids));
    }

    private static function uuid(mixed $value): bool
    {
        return is_string($value) && Str::isUuid($value);
    }
}
