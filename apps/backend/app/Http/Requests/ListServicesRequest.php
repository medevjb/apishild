<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class ListServicesRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['name' => 'services.name', 'created_at' => 'services.created_at'];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    protected function idColumn(): string
    {
        return 'services.id';
    }
}
