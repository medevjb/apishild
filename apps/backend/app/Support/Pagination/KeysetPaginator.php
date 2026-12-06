<?php

declare(strict_types=1);

namespace App\Support\Pagination;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Keyset (cursor) pagination with a total order: (sort expression, id), both in the
 * requested direction (API.md §7). O(limit) per page, stable under concurrent inserts.
 */
final class KeysetPaginator
{
    private const SORT_KEY_ALIAS = 'apishield_sort_key';

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>|null  $context  carried in every issued cursor (must also be part of $filters)
     * @return Page<TModel>
     */
    public function paginate(Builder $query, SortOption $sort, int $limit, ?string $encodedCursor, array $filters, ?array $context = null): Page
    {
        $fingerprint = Cursor::fingerprint(['sort' => $sort->key, 'filters' => $filters]);
        $cursor = $encodedCursor === null ? null : Cursor::decode($encodedCursor, $fingerprint);

        $pointsToNext = $cursor === null || $cursor->pointsToNext;
        // Walking backwards: invert the order, then reverse the fetched rows.
        $descending = $pointsToNext ? $sort->descending : ! $sort->descending;
        $direction = $descending ? 'desc' : 'asc';

        if ($query->getQuery()->columns === null) {
            $query->select($query->getModel()->getTable().'.*');
        }

        $query->selectRaw("({$sort->expression}) as ".self::SORT_KEY_ALIAS);

        if ($cursor !== null) {
            $operator = $descending ? '<' : '>';
            $query->whereRaw(
                "(({$sort->expression}), {$sort->idColumn}) {$operator} (?, ?)",
                [$cursor->value, $cursor->id],
            );
        }

        $rows = $query
            ->orderByRaw("({$sort->expression}) {$direction}")
            ->orderBy($sort->idColumn, $direction)
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $items = $rows->take($limit)->values();

        if (! $pointsToNext) {
            $items = $items->reverse()->values();
        }

        $first = $items->first();
        $last = $items->last();

        $next = null;
        $prev = null;

        if ($last !== null && ($pointsToNext ? $hasMore : true)) {
            $next = $this->cursorFor($last, true, $fingerprint, $context)->encode();
        }

        if ($first !== null && $cursor !== null && ($pointsToNext ? true : $hasMore)) {
            $prev = $this->cursorFor($first, false, $fingerprint, $context)->encode();
        }

        return new Page($items, $limit, $next, $prev);
    }

    /**
     * @param  array<string, string>|null  $context
     */
    private function cursorFor(Model $model, bool $pointsToNext, string $fingerprint, ?array $context): Cursor
    {
        $value = $model->getAttribute(self::SORT_KEY_ALIAS);
        $id = $model->getKey();

        return new Cursor(
            $pointsToNext,
            is_string($value) || is_int($value) || is_float($value) ? $value : null,
            is_string($id) ? $id : '',
            $fingerprint,
            $context,
        );
    }
}
