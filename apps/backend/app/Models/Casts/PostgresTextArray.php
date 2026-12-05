<?php

declare(strict_types=1);

namespace App\Models\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Casts a PostgreSQL text[] holding simple tokens (route methods: `*` or upper-case
 * method names) to a list of strings. Elements are validated, so no quoting is needed.
 *
 * @implements CastsAttributes<list<string>, mixed>
 */
final class PostgresTextArray implements CastsAttributes
{
    private const TOKEN = '/^[A-Z*]{1,16}$/';

    /**
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        if (! is_string($value) || $value === '{}') {
            return [];
        }

        $items = explode(',', trim($value, '{}'));

        return array_map(static fn (string $item): string => trim($item, '"'), $items);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("{$key} must be a list of strings.");
        }

        $tokens = [];

        foreach ($value as $item) {
            if (! is_string($item) || preg_match(self::TOKEN, $item) !== 1) {
                throw new InvalidArgumentException("{$key} contains an invalid element.");
            }

            $tokens[] = $item;
        }

        return '{'.implode(',', $tokens).'}';
    }
}
