<?php

declare(strict_types=1);

namespace App\Domain\Policies;

use App\Http\Errors\ApiException;

/**
 * Per-type policy config schemas (DOMAIN_MODEL §6.4, §8.1, openapi RateLimitConfig,
 * IpPolicyConfig, CorsPolicyConfig, WebhookSignatureConfig). Strict JSON types (no string-to-int coercion),
 * unknown members rejected. Returns the canonical stored form: arrays sorted, header
 * names lower-cased. Field paths are relative to the request body (`config.…`).
 */
final class PolicyConfig
{
    public const TYPES = ['rate_limit', 'ip', 'cors', 'webhook_signature'];

    public const WEBHOOK_PROVIDERS = ['github', 'stripe', 'slack', 'standard_webhooks'];

    public const MAX_CIDRS = 50;

    public const MAX_CORS_ORIGINS = 20;

    public const CORS_METHODS = ['DELETE', 'GET', 'HEAD', 'OPTIONS', 'PATCH', 'POST', 'PUT'];

    private const ORIGIN = '/^(\*|https?:\/\/[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*(:[1-9][0-9]{0,4})?)\z/';

    private const HEADER = '/^[A-Za-z0-9-]{1,64}\z/';

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public static function canonical(string $type, mixed $config): array
    {
        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            throw ApiException::fieldInvalid('config', 'The config must be an object.');
        }

        return match ($type) {
            'rate_limit' => self::rateLimit($config),
            'ip' => self::ip($config),
            'cors' => self::cors($config),
            'webhook_signature' => self::webhookSignature($config),
            default => throw ApiException::fieldInvalid('type', 'The type must be rate_limit, ip, cors or webhook_signature.'),
        };
    }

    /**
     * @param  array<mixed>  $config
     * @return array{key_by: string, requests: int, window_seconds: int}
     */
    private static function rateLimit(array $config): array
    {
        self::assertMembers($config, ['requests', 'window_seconds', 'key_by']);

        return [
            'key_by' => self::enum($config['key_by'], ['consumer', 'ip'], 'config.key_by'),
            'requests' => self::integer($config['requests'], 1, 100000, 'config.requests'),
            'window_seconds' => self::integer($config['window_seconds'], 1, 86400, 'config.window_seconds'),
        ];
    }

    /**
     * `tolerance_seconds` is null for github (no signed timestamp) and 30–3600 otherwise.
     *
     * @param  array<mixed>  $config
     * @return array{max_body_bytes: int, provider: string, tolerance_seconds: int|null}
     */
    private static function webhookSignature(array $config): array
    {
        self::assertMembers($config, ['provider', 'tolerance_seconds', 'max_body_bytes']);

        $provider = self::enum($config['provider'], self::WEBHOOK_PROVIDERS, 'config.provider');
        $tolerance = $config['tolerance_seconds'];

        if ($provider === 'github') {
            if ($tolerance !== null) {
                throw ApiException::fieldInvalid('config.tolerance_seconds', 'GitHub signs no timestamp: tolerance_seconds must be null.');
            }
        } else {
            $tolerance = self::integer($tolerance, 30, 3600, 'config.tolerance_seconds');
        }

        return [
            'max_body_bytes' => self::integer($config['max_body_bytes'], 1024, 4194304, 'config.max_body_bytes'),
            'provider' => $provider,
            'tolerance_seconds' => $tolerance,
        ];
    }

    /**
     * @param  array<mixed>  $config
     * @return array{allow: list<string>, deny: list<string>}
     */
    private static function ip(array $config): array
    {
        self::assertMembers($config, ['allow', 'deny']);

        $lists = [];
        $entries = [];
        $fields = [];

        foreach (['allow', 'deny'] as $list) {
            $items = $config[$list];

            if (! is_array($items) || ! array_is_list($items)) {
                throw ApiException::fieldInvalid("config.{$list}", "The {$list} list must be an array of CIDRs.");
            }

            if (count($items) > self::MAX_CIDRS) {
                throw ApiException::limitExceeded('cidrs', self::MAX_CIDRS);
            }

            $seen = [];

            foreach ($items as $i => $item) {
                $field = "config.{$list}.{$i}";

                if (! is_string($item)) {
                    throw ApiException::fieldInvalid($field, 'Each entry must be a CIDR such as 10.0.0.0/8 or 2001:db8::/32.');
                }

                $cidr = Cidr::parse($item);

                if (! $cidr->valid) {
                    throw ApiException::fieldInvalid($field, 'Each entry must be a CIDR such as 10.0.0.0/8 or 2001:db8::/32.');
                }

                if (! $cidr->isCanonical()) {
                    $entries[] = ['field' => $field, 'value' => $item, 'canonical' => $cidr->canonical];
                    $fields[$field] = [$cidr->canonical === null
                        ? 'IPv4-mapped and IPv4-compatible IPv6 addresses are not allowed; use the IPv4 form.'
                        : "Not canonical; use {$cidr->canonical}."];

                    continue;
                }

                if (isset($seen[$item])) {
                    throw ApiException::fieldInvalid($field, 'Duplicate CIDR.');
                }

                $seen[$item] = true;
            }

            $sorted = array_keys($seen);
            sort($sorted, SORT_STRING);
            $lists[$list] = array_map('strval', $sorted);
        }

        if ($entries !== []) {
            throw new ApiException(422, 'cidr_not_canonical', 'One or more CIDRs are not in canonical form.', ['entries' => $entries], $fields);
        }

        if ($lists['allow'] === [] && $lists['deny'] === []) {
            throw ApiException::fieldInvalid('config', 'An ip policy needs at least one allow or deny entry.');
        }

        return ['allow' => $lists['allow'], 'deny' => $lists['deny']];
    }

    /**
     * @param  array<mixed>  $config
     * @return array<string, mixed>
     */
    private static function cors(array $config): array
    {
        self::assertMembers($config, ['allow_origins', 'allow_methods', 'allow_headers', 'expose_headers', 'max_age_seconds', 'allow_credentials']);

        if (! is_bool($config['allow_credentials'])) {
            throw ApiException::fieldInvalid('config.allow_credentials', 'allow_credentials must be true or false.');
        }

        $origins = $config['allow_origins'];

        if (! is_array($origins) || ! array_is_list($origins) || $origins === []) {
            throw ApiException::fieldInvalid('config.allow_origins', 'allow_origins must be a non-empty array.');
        }

        if (count($origins) > self::MAX_CORS_ORIGINS) {
            throw ApiException::limitExceeded('cors_origins', self::MAX_CORS_ORIGINS);
        }

        $seen = [];

        foreach ($origins as $i => $origin) {
            if (! is_string($origin) || ! self::validOrigin($origin)) {
                throw ApiException::fieldInvalid("config.allow_origins.{$i}", 'Each origin must be "*" or scheme://host[:port] in lower case, without a path or the default port.');
            }

            if (isset($seen[$origin])) {
                throw ApiException::fieldInvalid("config.allow_origins.{$i}", 'Duplicate origin.');
            }

            $seen[$origin] = true;
        }

        if (isset($seen['*']) && (count($seen) > 1 || $config['allow_credentials'])) {
            throw ApiException::rule(422, 'cors_credentials_wildcard', 'config.allow_origins');
        }

        $methods = $config['allow_methods'];

        if (! is_array($methods) || ! array_is_list($methods) || $methods === [] || count($methods) > 7) {
            throw ApiException::fieldInvalid('config.allow_methods', 'allow_methods must list 1 to 7 methods.');
        }

        foreach ($methods as $i => $method) {
            if (! is_string($method) || ! in_array($method, self::CORS_METHODS, true)) {
                throw ApiException::fieldInvalid("config.allow_methods.{$i}", 'Unknown method.');
            }
        }

        if (count(array_unique($methods)) !== count($methods)) {
            throw ApiException::fieldInvalid('config.allow_methods', 'Duplicate method.');
        }

        $maxAge = $config['max_age_seconds'];

        if ($maxAge !== null) {
            $maxAge = self::integer($maxAge, 0, 86400, 'config.max_age_seconds');
        }

        $sortedOrigins = array_map('strval', array_keys($seen));
        sort($sortedOrigins, SORT_STRING);
        sort($methods, SORT_STRING);

        return [
            'allow_credentials' => $config['allow_credentials'],
            'allow_headers' => self::headers($config['allow_headers'], 'config.allow_headers'),
            'allow_methods' => $methods,
            'allow_origins' => $sortedOrigins,
            'expose_headers' => self::headers($config['expose_headers'], 'config.expose_headers'),
            'max_age_seconds' => $maxAge,
        ];
    }

    private static function validOrigin(string $origin): bool
    {
        if ($origin === '*') {
            return true;
        }

        if (strlen($origin) > 262 || preg_match(self::ORIGIN, $origin) !== 1) {
            return false;
        }

        $scheme = str_starts_with($origin, 'https://') ? 'https' : 'http';
        $rest = substr($origin, strlen($scheme) + 3);
        $port = null;

        if (str_contains($rest, ':')) {
            [$rest, $portText] = explode(':', $rest, 2);
            $port = (int) $portText;

            if ($port > 65535 || ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
                return false;
            }
        }

        // A host made of digits and dots must be a canonical IPv4 address.
        if (preg_match('/^[0-9.]+\z/', $rest) === 1) {
            $octets = explode('.', $rest);

            if (count($octets) !== 4) {
                return false;
            }

            foreach ($octets as $octet) {
                if ($octet === '' || (int) $octet > 255 || (string) (int) $octet !== $octet) {
                    return false;
                }
            }
        }

        return strlen($rest) <= 253;
    }

    /**
     * @return list<string>
     */
    private static function headers(mixed $value, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 20) {
            throw ApiException::fieldInvalid($field, 'Provide up to 20 header names.');
        }

        $out = [];

        foreach ($value as $i => $name) {
            if (! is_string($name) || preg_match(self::HEADER, $name) !== 1) {
                throw ApiException::fieldInvalid("{$field}.{$i}", 'Header names use A-Z, a-z, 0-9 and "-" (1 to 64 characters).');
            }

            $lower = strtolower($name);

            if (isset($out[$lower])) {
                throw ApiException::fieldInvalid("{$field}.{$i}", 'Duplicate header name.');
            }

            $out[$lower] = true;
        }

        $names = array_map('strval', array_keys($out));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param  array<mixed>  $config
     * @param  list<string>  $members
     */
    private static function assertMembers(array $config, array $members): void
    {
        foreach (array_keys($config) as $key) {
            if (! in_array($key, $members, true)) {
                throw ApiException::fieldInvalid('config.'.$key, 'Unknown member.');
            }
        }

        foreach ($members as $member) {
            if (! array_key_exists($member, $config)) {
                throw ApiException::fieldInvalid('config.'.$member, 'This member is required.');
            }
        }
    }

    private static function integer(mixed $value, int $min, int $max, string $field): int
    {
        if (! is_int($value) || $value < $min || $value > $max) {
            throw ApiException::fieldInvalid($field, "Must be an integer between {$min} and {$max}.");
        }

        return $value;
    }

    /**
     * @param  list<string>  $allowed
     */
    private static function enum(mixed $value, array $allowed, string $field): string
    {
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            throw ApiException::fieldInvalid($field, 'Must be one of: '.implode(', ', $allowed).'.');
        }

        return $value;
    }
}
