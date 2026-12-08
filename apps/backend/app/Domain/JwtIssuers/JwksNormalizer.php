<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

use App\Domain\Gateway\Rendering\CanonicalJson;

/**
 * Normalises a JWKS to the stored form (GATEWAY_CONTRACT §13.4.6.1): only RSA (≥ 2048 bit)
 * and EC P-256/P-384 public signing keys survive, every other member (private parts,
 * certificates, key_ops) is removed and `use` is set to `sig`. The digest is the sha256 of
 * the canonical bytes of the stored object.
 */
final class JwksNormalizer
{
    public const MAX_INPUT_BYTES = 65536;

    public const MAX_INPUT_KEYS = 50;

    public const MAX_KEYS = 20;

    /** Algorithms each key family can verify (§13.4.6). */
    public const COMPATIBLE = [
        'RSA' => ['PS256', 'RS256', 'RS384', 'RS512'],
        'P-256' => ['ES256'],
        'P-384' => ['ES384'],
    ];

    private const B64URL = '/^[A-Za-z0-9_-]+\z/';

    private const KID = '/^[\x21-\x7E]{1,128}\z/';

    /**
     * @return array{jwks: array{keys: list<array<string, string>>}, digest: string, count: int, dropped: int}
     *
     * @throws JwksInvalid
     */
    public static function normalize(mixed $input): array
    {
        if (! is_array($input) || ($input !== [] && array_is_list($input)) || ! is_array($input['keys'] ?? null) || ! array_is_list($input['keys'])) {
            throw new JwksInvalid('invalid_jwks');
        }

        if (count($input['keys']) > self::MAX_INPUT_KEYS) {
            throw new JwksInvalid('invalid_jwks');
        }

        $keys = [];
        $dropped = 0;

        foreach ($input['keys'] as $candidate) {
            $key = self::key($candidate);

            if ($key === null) {
                $dropped++;

                continue;
            }

            $keys[] = $key;
        }

        $keys = self::sortUnique($keys);

        if ($keys === []) {
            throw new JwksInvalid('no_usable_keys', $dropped);
        }

        if (count($keys) > self::MAX_KEYS) {
            throw new JwksInvalid('too_many_keys', $dropped);
        }

        $jwks = ['keys' => $keys];

        return [
            'jwks' => $jwks,
            'digest' => hash('sha256', CanonicalJson::encode($jwks)),
            'count' => count($keys),
            'dropped' => $dropped,
        ];
    }

    /**
     * Sorted by (kid or "", alg or "", kty, n or x); exact duplicates removed.
     *
     * @param  list<array<string, string>>  $keys
     * @return list<array<string, string>>
     */
    public static function sortUnique(array $keys): array
    {
        $unique = [];

        foreach ($keys as $key) {
            ksort($key, SORT_STRING);
            $unique[CanonicalJson::encode($key)] = $key;
        }

        $keys = array_values($unique);

        usort($keys, static fn (array $a, array $b): int => [$a['kid'] ?? '', $a['alg'] ?? '', $a['kty'], $a['n'] ?? $a['x'] ?? '']
            <=> [$b['kid'] ?? '', $b['alg'] ?? '', $b['kty'], $b['n'] ?? $b['x'] ?? '']);

        return $keys;
    }

    /**
     * Algorithms a stored key can verify.
     *
     * @param  array<string, string>  $key
     * @return list<string>
     */
    public static function compatible(array $key): array
    {
        $family = $key['kty'] === 'RSA' ? 'RSA' : ($key['crv'] ?? '');

        return self::COMPATIBLE[$family] ?? [];
    }

    /**
     * @return array<string, string>|null null = dropped
     */
    private static function key(mixed $jwk): ?array
    {
        if (! is_array($jwk) || ($jwk !== [] && array_is_list($jwk))) {
            return null;
        }

        $kty = $jwk['kty'] ?? null;

        if ($kty !== 'RSA' && $kty !== 'EC') {
            return null;
        }

        if (array_key_exists('use', $jwk) && $jwk['use'] !== 'sig') {
            return null;
        }

        if (array_key_exists('key_ops', $jwk) && (! is_array($jwk['key_ops']) || ! in_array('verify', $jwk['key_ops'], true))) {
            return null;
        }

        $out = ['kty' => $kty, 'use' => 'sig'];

        if ($kty === 'RSA') {
            $n = self::decode($jwk['n'] ?? null);
            $e = self::decode($jwk['e'] ?? null);

            if ($n === null || $e === null || strlen($n) < 256) {
                return null;
            }

            $out['n'] = (string) $jwk['n'];
            $out['e'] = (string) $jwk['e'];
            $family = 'RSA';
        } else {
            $crv = $jwk['crv'] ?? null;
            $size = match ($crv) {
                'P-256' => 32,
                'P-384' => 48,
                default => null,
            };
            $x = self::decode($jwk['x'] ?? null);
            $y = self::decode($jwk['y'] ?? null);

            if ($size === null || $x === null || $y === null || strlen($x) !== $size || strlen($y) !== $size) {
                return null;
            }

            /** @var string $crv */
            $out['crv'] = $crv;
            $out['x'] = (string) $jwk['x'];
            $out['y'] = (string) $jwk['y'];
            $family = $crv;
        }

        if (array_key_exists('kid', $jwk)) {
            if (! is_string($jwk['kid']) || preg_match(self::KID, $jwk['kid']) !== 1) {
                return null;
            }

            $out['kid'] = $jwk['kid'];
        }

        if (array_key_exists('alg', $jwk)) {
            if (! is_string($jwk['alg']) || ! in_array($jwk['alg'], self::COMPATIBLE[$family], true)) {
                return null;
            }

            $out['alg'] = $jwk['alg'];
        }

        ksort($out, SORT_STRING);

        return $out;
    }

    private static function decode(mixed $value): ?string
    {
        if (! is_string($value) || preg_match(self::B64URL, $value) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false || $decoded === '' ? null : $decoded;
    }
}
