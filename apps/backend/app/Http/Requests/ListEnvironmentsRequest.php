<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class ListEnvironmentsRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['name' => 'environments.name', 'created_at' => 'environments.created_at'];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    protected function idColumn(): string
    {
        return 'environments.id';
    }
}
