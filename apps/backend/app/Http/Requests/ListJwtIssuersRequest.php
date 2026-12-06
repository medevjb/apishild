<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class ListJwtIssuersRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['name' => 'jwt_issuers.name', 'created_at' => 'jwt_issuers.created_at'];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    protected function idColumn(): string
    {
        return 'jwt_issuers.id';
    }
}
