<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class ListConsumersRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['name' => 'consumers.name', 'created_at' => 'consumers.created_at'];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    protected function idColumn(): string
    {
        return 'consumers.id';
    }
}
