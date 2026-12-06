<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * Field rules for API key requests (openapi `CreateApiKeyRequest`, `RotateApiKeyRequest`,
 * GATEWAY_CONTRACT §13.5.5). Timestamps are RFC 3339 with an explicit offset.
 */
final class KeyRules
{
    public const RFC3339 = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})\z/';

    /** A new expiry must be more than 60 s in the future. */
    public const MIN_LEAD_SECONDS = 60;

    /** A rotation grace period ends at most 7 days from now. */
    public const MAX_GRACE_SECONDS = 7 * 86400;

    /**
     * @return list<mixed>
     */
    public static function expiry(): array
    {
        return ['sometimes', 'nullable', 'string', 'regex:'.self::RFC3339, self::window(self::MIN_LEAD_SECONDS, null)];
    }

    /**
     * @return list<mixed>
     */
    public static function grace(): array
    {
        return ['sometimes', 'nullable', 'string', 'regex:'.self::RFC3339, self::window(self::MIN_LEAD_SECONDS, self::MAX_GRACE_SECONDS)];
    }

    public static function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value)->utc();
    }

    private static function window(int $minLead, ?int $maxLead): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($minLead, $maxLead): void {
            if (! is_string($value) || preg_match(self::RFC3339, $value) !== 1) {
                return;
            }

            try {
                $at = CarbonImmutable::parse($value);
            } catch (Throwable) {
                $fail('The :attribute field must be a valid RFC 3339 date-time.');

                return;
            }

            $now = CarbonImmutable::now();

            if ($at->lessThanOrEqualTo($now->addSeconds($minLead))) {
                $fail('The :attribute field must be more than 60 seconds in the future.');
            } elseif ($maxLead !== null && $at->greaterThan($now->addSeconds($maxLead))) {
                $fail('The :attribute field must be at most 7 days in the future.');
            }
        };
    }
}
