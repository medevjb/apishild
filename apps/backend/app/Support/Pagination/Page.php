<?php

declare(strict_types=1);

namespace App\Support\Pagination;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * @template TModel of Model
 */
final readonly class Page
{
    /**
     * @param  Collection<int, TModel>  $items
     */
    public function __construct(
        public Collection $items,
        public int $limit,
        public ?string $nextCursor,
        public ?string $prevCursor,
    ) {}

    /**
     * @return array{limit: int, next_cursor: string|null, prev_cursor: string|null}
     */
    public function meta(): array
    {
        return [
            'limit' => $this->limit,
            'next_cursor' => $this->nextCursor,
            'prev_cursor' => $this->prevCursor,
        ];
    }
}
