<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

/**
 * Domain-level diff keyed by resource id (openapi `ConfigurationDiff`, without the
 * from/to sides). Lists are sorted by id; field changes by field.
 */
final class SpecDiff
{
    private const SERVICE_FIELDS = ['connect_timeout_ms', 'name', 'protocol', 'request_timeout_ms', 'targets'];

    private const ROUTE_FIELDS = ['methods', 'name', 'path', 'path_match', 'prefix_rewrite', 'priority', 'service_id'];

    /**
     * @param  array<mixed>|null  $from  null = the empty configuration
     * @param  array<mixed>  $to
     * @return array{has_changes: bool, services: array{added: list<mixed>, removed: list<mixed>, changed: list<mixed>}, routes: array{added: list<mixed>, removed: list<mixed>, changed: list<mixed>}}
     */
    public static function between(?array $from, array $to): array
    {
        $services = self::diff(self::list($from, 'services'), self::list($to, 'services'), self::SERVICE_FIELDS);
        $routes = self::diff(self::list($from, 'routes'), self::list($to, 'routes'), self::ROUTE_FIELDS);

        $hasChanges = false;

        foreach ([$services, $routes] as $part) {
            $hasChanges = $hasChanges || $part['added'] !== [] || $part['removed'] !== [] || $part['changed'] !== [];
        }

        return ['has_changes' => $hasChanges, 'services' => $services, 'routes' => $routes];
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

                if ($old !== $new) {
                    $changes[] = ['field' => $field, 'before' => $old, 'after' => $new];
                }
            }

            if ($changes !== []) {
                $changed[] = ['id' => (string) $id, 'name' => $after['name'] ?? '', 'changes' => $changes];
            }
        }

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }
}
