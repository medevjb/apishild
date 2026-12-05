<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use Illuminate\Database\Eloquent\Model;

final class Snapshot
{
    /**
     * Serialisable attributes of a model (hidden attributes excluded). The redactor then
     * keeps only allow-listed fields.
     *
     * @return array<string, mixed>
     */
    public static function of(Model $model): array
    {
        return $model->attributesToArray();
    }
}
