<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class ListProjectsRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['name' => 'projects.name', 'created_at' => 'projects.created_at'];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    protected function idColumn(): string
    {
        return 'projects.id';
    }
}
