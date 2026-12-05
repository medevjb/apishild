<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\Pagination\Page;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `{"data": [...], "meta": {"limit", "next_cursor", "prev_cursor"}}` (API.md §1, §7).
 */
final class PageResponse
{
    /**
     * @template TModel of Model
     *
     * @param  Page<TModel>  $page
     * @param  class-string<JsonResource>  $resource
     */
    public static function make(Page $page, string $resource, Request $request): JsonResponse
    {
        return new JsonResponse([
            'data' => $page->items
                ->map(static fn (Model $item): array => (array) (new $resource($item))->toArray($request))
                ->all(),
            'meta' => $page->meta(),
        ]);
    }

    /**
     * Like make(), with a mapper for resources that need per-page context.
     *
     * @template TModel of Model
     *
     * @param  Page<TModel>  $page
     * @param  Closure(TModel): array<string, mixed>  $map
     */
    public static function map(Page $page, Closure $map): JsonResponse
    {
        return new JsonResponse([
            'data' => $page->items->map(static fn (Model $item): array => $map($item))->values()->all(),
            'meta' => $page->meta(),
        ]);
    }
}
