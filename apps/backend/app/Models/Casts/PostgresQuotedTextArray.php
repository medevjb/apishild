<?php

declare(strict_types=1);

namespace App\Models\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Casts a PostgreSQL text[] of printable ASCII strings (JWT audiences, algorithms) to a
 * list. Every element is written double-quoted with `"` and `\` escaped, so commas,
 * braces and quotes inside values are safe; NULL elements are never produced.
 *
 * @implements CastsAttributes<list<string>, mixed>
 */
final class PostgresQuotedTextArray implements CastsAttributes
{
    private const ELEMENT = '/^[\x21-\x7E]{1,512}$/';

    /**
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        return is_string($value) ? self::parse($value) : [];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("{$key} must be a list of strings.");
        }

        return self::literal(array_values($value), $key);
    }

    /**
     * @param  list<mixed>  $items
     */
    public static function literal(array $items, string $key = 'value'): string
    {
        $quoted = [];

        foreach ($items as $item) {
            if (! is_string($item) || preg_match(self::ELEMENT, $item) !== 1) {
                throw new InvalidArgumentException("{$key} contains an invalid element.");
            }

            $quoted[] = '"'.addcslashes($item, '"\\').'"';
        }

        return '{'.implode(',', $quoted).'}';
    }

    /**
     * Parses a one-dimensional array literal as PostgreSQL prints it.
     *
     * @return list<string>
     */
    public static function parse(string $literal): array
    {
        $length = strlen($literal);

        if ($length < 2 || $literal[0] !== '{' || $literal[$length - 1] !== '}') {
            return [];
        }

        $items = [];
        $i = 1;

        while ($i < $length - 1) {
            $item = '';

            if ($literal[$i] === '"') {
                $i++;

                while ($i < $length - 1 && $literal[$i] !== '"') {
                    if ($literal[$i] === '\\') {
                        $i++;
                    }

                    $item .= $literal[$i];
                    $i++;
                }

                $i++; // closing quote
            } else {
                while ($i < $length - 1 && $literal[$i] !== ',') {
                    $item .= $literal[$i];
                    $i++;
                }
            }

            $items[] = $item;
            $i++; // comma
        }

        return $items;
    }
}
