<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

/**
 * The algorithm allowlist applied at render time (GATEWAY_CONTRACT §13.4.6, ADR-0016
 * §18): `jwt_authn` has no algorithm field, so keys are filtered and pinned to the
 * issuer's allowed algorithms instead.
 */
final class RenderedJwks
{
    /**
     * @param  list<array<string, string>>  $storedKeys
     * @param  list<string>  $algorithms
     * @return list<array<string, string>> empty = no usable key (problem jwks_no_usable_keys)
     */
    public static function keys(array $storedKeys, array $algorithms): array
    {
        $out = [];

        foreach ($storedKeys as $key) {
            $allowed = array_values(array_intersect(JwksNormalizer::compatible($key), $algorithms));
            sort($allowed, SORT_STRING);

            if (isset($key['alg'])) {
                if (in_array($key['alg'], $allowed, true)) {
                    $out[] = $key;
                }

                continue;
            }

            foreach ($allowed as $alg) {
                $out[] = $key + ['alg' => $alg];
            }
        }

        return JwksNormalizer::sortUnique($out);
    }
}
