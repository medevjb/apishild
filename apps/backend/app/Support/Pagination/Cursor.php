<?php

declare(strict_types=1);

namespace App\Support\Pagination;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Opaque keyset cursor: direction, last sort value, last id and a fingerprint of the
 * sort and filters it was issued for (API.md §7: a cursor is bound to them).
 */
final readonly class Cursor
{
    public function __construct(
        public bool $pointsToNext,
        public string|int|float|null $value,
        public string $id,
        public string $fingerprint,
    ) {}

    public function encode(): string
    {
        $json = json_encode([
            'n' => $this->pointsToNext,
            'v' => $this->value,
            'i' => $this->id,
            'f' => $this->fingerprint,
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    public static function decode(string $encoded, string $expectedFingerprint): self
    {
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);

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

        return new self($data['n'], $value, $data['i'], $data['f']);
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
