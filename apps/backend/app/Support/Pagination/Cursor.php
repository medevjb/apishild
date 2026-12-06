<?php

declare(strict_types=1);

namespace App\Support\Pagination;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Opaque keyset cursor: direction, last sort value, last id and a fingerprint of the
 * sort and filters it was issued for (API.md §7: a cursor is bound to them). An optional
 * context carries state that later pages must reuse, e.g. the resolved time window of
 * request logs (API.md §15.2); it is covered by the fingerprint through the filters.
 */
final readonly class Cursor
{
    public function __construct(
        public bool $pointsToNext,
        public string|int|float|null $value,
        public string $id,
        public string $fingerprint,
        /** @var array<string, string>|null */
        public ?array $context = null,
    ) {}

    public function encode(): string
    {
        $data = [
            'n' => $this->pointsToNext,
            'v' => $this->value,
            'i' => $this->id,
            'f' => $this->fingerprint,
        ];

        if ($this->context !== null) {
            $data['x'] = $this->context;
        }

        $json = json_encode($data, JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    public static function decode(string $encoded, string $expectedFingerprint): self
    {
        $data = self::payload($encoded);

        if (
            ! is_array($data)
            || ! is_bool($data['n'] ?? null)
            || ! is_string($data['i'] ?? null)
            || ! Str::isUuid($data['i'])
            || ! is_string($data['f'] ?? null)
            || ! (is_scalar($data['v'] ?? null) || ($data['v'] ?? null) === null)
            || is_bool($data['v'])
        ) {
            throw ValidationException::withMessages(['cursor' => ['The cursor is invalid.']]);
        }

        if (! hash_equals($expectedFingerprint, $data['f'])) {
            throw ValidationException::withMessages([
                'cursor' => ['The cursor does not match the current sort and filters.'],
            ]);
        }

        /** @var string|int|float|null $value */
        $value = $data['v'];

        return new self($data['n'], $value, $data['i'], $data['f'], self::contextOf($data));
    }

    /**
     * The context of a cursor before its fingerprint can be checked (the fingerprint
     * covers the context, so a tampered context fails decode() afterwards). Null when the
     * cursor is malformed or has no context.
     *
     * @return array<string, string>|null
     */
    public static function peekContext(string $encoded): ?array
    {
        $data = self::payload($encoded);

        return is_array($data) ? self::contextOf($data) : null;
    }

    private static function payload(string $encoded): mixed
    {
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $json === false ? null : json_decode($json, true, 4);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, string>|null
     */
    private static function contextOf(array $data): ?array
    {
        $context = $data['x'] ?? null;

        if (! is_array($context)) {
            return null;
        }

        $clean = [];

        foreach ($context as $key => $item) {
            if (! is_string($key) || ! is_string($item) || strlen($item) > 64) {
                return null;
            }

            $clean[$key] = $item;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $sortAndFilters
     */
    public static function fingerprint(array $sortAndFilters): string
    {
        ksort($sortAndFilters);

        return substr(hash('sha256', json_encode($sortAndFilters, JSON_THROW_ON_ERROR)), 0, 16);
    }
}
