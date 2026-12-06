<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

/**
 * Domain-level diff keyed by resource id (openapi `ConfigurationDiff`, without the
 * from/to sides). Lists are sorted by id; field changes by field.
 */
final class SpecDiff
{
    private const SERVICE_FIELDS = ['connect_timeout_ms', 'health_check', 'name', 'protocol', 'request_timeout_ms', 'targets'];

    private const ROUTE_FIELDS = ['auth', 'jwt_issuer_id', 'methods', 'name', 'path', 'path_match', 'policy_ids', 'prefix_rewrite', 'priority', 'retries', 'service_id'];

    private const ISSUER_FIELDS = ['algorithms', 'audiences', 'clock_skew_seconds', 'issuer', 'jwks', 'jwks_digest', 'name'];

    private const POLICY_FIELDS = ['config', 'name', 'type'];

    /**
     * @param  array<mixed>|null  $from  null = the empty configuration
     * @param  array<mixed>  $to
     * @return array{has_changes: bool, services: array{added: list<mixed>, removed: list<mixed>, changed: list<mixed>}, routes: array{added: list<mixed>, removed: list<mixed>, changed: list<mixed>}, jwt_issuers: array{added: list<mixed>, removed: list<mixed>, changed: list<mixed>}, policies: array{added: list<mixed>, removed: list<mixed>, changed: list<mixed>}}
     */
    public static function between(?array $from, array $to): array
    {
        // Both sides as schema_version 2, so a v1 → v2 upgrade alone shows no change.
        $from = $from === null ? null : Spec::upgrade($from);
        $to = Spec::upgrade($to);

        $services = self::diff(self::list($from, 'services'), self::list($to, 'services'), self::SERVICE_FIELDS);
        $routes = self::diff(self::list($from, 'routes'), self::list($to, 'routes'), self::ROUTE_FIELDS);
        $issuers = self::diff(self::list($from, 'jwt_issuers'), self::list($to, 'jwt_issuers'), self::ISSUER_FIELDS);
        $policies = self::diff(self::list($from, 'policies'), self::list($to, 'policies'), self::POLICY_FIELDS);

        $hasChanges = false;

        foreach ([$services, $routes, $issuers, $policies] as $part) {
            $hasChanges = $hasChanges || $part['added'] !== [] || $part['removed'] !== [] || $part['changed'] !== [];
        }

        return ['has_changes' => $hasChanges, 'services' => $services, 'routes' => $routes, 'jwt_issuers' => $issuers, 'policies' => $policies];
    }

    /**
     * @param  array<mixed>|null  $spec
     * @return array<string, array<string, mixed>>
     */
    private static function list(?array $spec, string $key): array
    {
        $items = [];

        foreach ((is_array($spec[$key] ?? null) ? $spec[$key] : []) as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                /** @var array<string, mixed> $item */
                $items[$item['id']] = $item;
            }
        }

        ksort($items, SORT_STRING);

        return $items;
    }

    /**
     * @param  array<string, array<string, mixed>>  $from
     * @param  array<string, array<string, mixed>>  $to
     * @param  list<string>  $fields
     * @return array{added: list<mixed>, removed: list<mixed>, changed: list<mixed>}
     */
    private static function diff(array $from, array $to, array $fields): array
    {
        $added = array_values(array_diff_key($to, $from));
        $removed = array_values(array_diff_key($from, $to));
        $changed = [];

        foreach (array_intersect_key($to, $from) as $id => $after) {
            $before = $from[$id];
            $changes = [];

            foreach ($fields as $field) {
                $old = $before[$field] ?? null;
                $new = $after[$field] ?? null;

                // Compare canonically: jsonb does not keep object key order.
                if (self::canonical($old) !== self::canonical($new)) {
                    $changes[] = ['field' => $field, 'before' => $old, 'after' => $new];
                }
            }

            if ($changes !== []) {
                $changed[] = ['id' => (string) $id, 'name' => $after['name'] ?? '', 'changes' => $changes];
            }
        }

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }

    private static function canonical(mixed $value): string
    {
        return json_encode(self::sortKeys($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
