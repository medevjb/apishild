<?php

declare(strict_types=1);

namespace App\Domain\ApiKeys;

/**
 * API key material (GATEWAY_CONTRACT §13.5.1, KEY-01/KEY-10):
 * `ask_{env_tag}_{prefix}_{secret}`, 65 ASCII characters. Prefix (8) and secret (43) are
 * drawn uniformly from base62 with a CSPRNG by rejection sampling.
 */
final class ApiKeyGenerator
{
    public const FORMAT = '/\Aask_[0-9a-f]{8}_[0-9A-Za-z]{8}_[0-9A-Za-z]{43}\z/';

    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /** 248 = 4 × 62: bytes at or above it are rejected so `byte % 62` is uniform. */
    private const REJECT_FROM = 248;

    public function __construct(private readonly ApiKeyPepper $pepper) {}

    /**
     * Last 8 lower-case hex characters of the environment UUID (the random part of a UUIDv7).
     */
    public static function envTag(string $environmentId): string
    {
        return substr(str_replace('-', '', strtolower($environmentId)), -8);
    }

    public function prefix(): string
    {
        return self::base62(8);
    }

    public function generate(string $environmentId, string $prefix): GeneratedKey
    {
        $envTag = self::envTag($environmentId);
        $raw = 'ask_'.$envTag.'_'.$prefix.'_'.self::base62(43);

        return new GeneratedKey($raw, $envTag, $prefix, $this->pepper->digest($raw));
    }

    public static function base62(int $length): string
    {
        $out = '';

        while (strlen($out) < $length) {
            foreach (str_split(random_bytes(64)) as $byte) {
                $value = ord($byte);

                if ($value >= self::REJECT_FROM) {
                    continue;
                }

                $out .= self::ALPHABET[$value % 62];

                if (strlen($out) === $length) {
                    break;
                }
            }
        }

        return $out;
    }
}
