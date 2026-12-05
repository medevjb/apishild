<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Composition;

use JsonException;
use UnexpectedValueException;

/**
 * Builds the gateway composition from environment fragments (GATEWAY_CONTRACT §5.4).
 * Pure: fragments are taken as stored canonical bytes, never re-rendered.
 */
final class Composer
{
    /** sha256 of the empty fragment {"clusters":[],"virtual_host":null} (contract §5.2). */
    public const EMPTY_FRAGMENT_DIGEST = '274c17c4ccae342d484f4e823249dd118b08f49b44c0dffff97a02d9805d5b1c';

    public const EMPTY_FRAGMENT = '{"clusters":[],"virtual_host":null}';

    /**
     * @param  list<FragmentEntry>  $entries  empty fragments are excluded
     */
    public function compose(array $entries): Composition
    {
        $entries = array_values(array_filter($entries, static fn (FragmentEntry $e): bool => ! $e->isEmpty()));
        usort($entries, static fn (FragmentEntry $a, FragmentEntry $b): int => strcmp(strtolower($a->environmentId), strtolower($b->environmentId)));

        $lines = '';
        $clusters = [];
        $virtualHosts = [];
        $index = [];

        foreach ($entries as $entry) {
            $environmentId = strtolower($entry->environmentId);
            $lines .= $environmentId.':'.$entry->digest."\n";
            $index[] = ['environment_id' => $environmentId, 'digest' => $entry->digest];

            $fragment = self::decode($entry->bytes);

            foreach ($fragment['clusters'] as $cluster) {
                $clusters[$cluster['name']] = $cluster;
            }

            if ($fragment['virtual_host'] !== null) {
                $virtualHosts[] = $fragment['virtual_host'];
            }
        }

        ksort($clusters, SORT_STRING);
        usort($virtualHosts, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return new Composition($index, hash('sha256', $lines), $clusters, $virtualHosts);
    }

    /**
     * @return array{clusters: list<array{name: string}&array<string, mixed>>, virtual_host: (array{name: string}&array<string, mixed>)|null}
     */
    private static function decode(string $bytes): array
    {
        try {
            $fragment = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UnexpectedValueException('Stored fragment is not valid JSON.', 0, $e);
        }

        if (! is_array($fragment) || ! is_array($fragment['clusters'] ?? null) || ! array_key_exists('virtual_host', $fragment)) {
            throw new UnexpectedValueException('Stored fragment has an unexpected shape.');
        }

        foreach ($fragment['clusters'] as $cluster) {
            if (! is_array($cluster) || ! is_string($cluster['name'] ?? null)) {
                throw new UnexpectedValueException('Stored fragment has an unexpected cluster shape.');
            }
        }

        if ($fragment['virtual_host'] !== null && (! is_array($fragment['virtual_host']) || ! is_string($fragment['virtual_host']['name'] ?? null))) {
            throw new UnexpectedValueException('Stored fragment has an unexpected virtual host shape.');
        }

        /** @var array{clusters: list<array{name: string}&array<string, mixed>>, virtual_host: (array{name: string}&array<string, mixed>)|null} */
        return $fragment;
    }
}
