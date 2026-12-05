<?php

declare(strict_types=1);

namespace App\Support\Pagination;

/**
 * One allow-listed sort: a trusted SQL expression (never user input), a direction and
 * the tie-breaking id column (API.md §7).
 */
final readonly class SortOption
{
    /**
     * @param  literal-string  $expression
     * @param  literal-string  $idColumn
     */
    public function __construct(
        public string $key,
        public string $expression,
        public bool $descending,
        public string $idColumn,
    ) {}

    /**
     * @param  array<string, literal-string>  $expressions  sort field => trusted SQL expression
     * @param  literal-string  $idColumn
     */
    public static function parse(string $requested, array $expressions, string $idColumn): self
    {
        $descending = str_starts_with($requested, '-');
        $field = ltrim($requested, '-');

        if (! array_key_exists($field, $expressions)) {
            throw new \InvalidArgumentException("Unsupported sort field [{$field}].");
        }

        return new self($requested, $expressions[$field], $descending, $idColumn);
    }
}
