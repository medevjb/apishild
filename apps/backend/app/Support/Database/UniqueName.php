<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Http\Errors\ApiException;
use Illuminate\Database\Eloquent\Model;

/**
 * Case-insensitive name uniqueness among the non-deleted rows of one environment: a known
 * duplicate is 422 on `name`; a lost race still hits the partial unique index (409).
 */
final class UniqueName
{
    /**
     * @param  class-string<Model>  $model
     */
    public static function assertAvailable(string $model, string $environmentId, string $name, ?string $exceptId, string $message): void
    {
        $taken = $model::query()
            ->where('environment_id', $environmentId)
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($exceptId !== null, static fn ($q) => $q->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw ApiException::fieldInvalid('name', $message);
        }
    }
}
