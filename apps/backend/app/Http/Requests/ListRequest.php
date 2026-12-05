<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\Pagination\SortOption;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shared collection query parameters (API.md §7): limit 1..100 (default 25), opaque
 * cursor, `q` search and one allow-listed sort. Out-of-range or unknown values → 422.
 */
abstract class ListRequest extends FormRequest
{
    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Sort field => trusted SQL expression.
     *
     * @return array<string, literal-string>
     */
    abstract protected function sortExpressions(): array;

    abstract protected function defaultSort(): string;

    /**
     * @return literal-string
     */
    abstract protected function idColumn(): string;

    /**
     * Additional filter rules (merged into rules()).
     *
     * @return array<string, mixed>
     */
    protected function filterRules(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $sorts = [];

        foreach (array_keys($this->sortExpressions()) as $field) {
            $sorts[] = $field;
            $sorts[] = '-'.$field;
        }

        return [
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
            'cursor' => ['sometimes', 'string', 'max:512'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'sort' => ['sometimes', 'string', Rule::in($sorts)],
        ] + $this->filterRules();
    }

    public function limit(): int
    {
        return $this->integer('limit', self::DEFAULT_LIMIT);
    }

    public function cursor(): ?string
    {
        $cursor = $this->validated('cursor');

        return is_string($cursor) ? $cursor : null;
    }

    public function search(): ?string
    {
        $q = $this->validated('q');

        return is_string($q) && $q !== '' ? $q : null;
    }

    public function sort(): SortOption
    {
        $sort = $this->validated('sort');

        return SortOption::parse(
            is_string($sort) ? $sort : $this->defaultSort(),
            $this->sortExpressions(),
            $this->idColumn(),
        );
    }

    /**
     * Filters that a cursor is bound to.
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return ['q' => $this->search()];
    }

    /**
     * Escapes LIKE wildcards so `q` is a literal substring.
     */
    public static function likePattern(string $value): string
    {
        return '%'.addcslashes($value, '%_\\').'%';
    }
}
