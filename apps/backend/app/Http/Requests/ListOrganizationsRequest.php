<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class ListOrganizationsRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['name' => 'organizations.name', 'created_at' => 'organizations.created_at'];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    protected function idColumn(): string
    {
        return 'organizations.id';
    }
}
