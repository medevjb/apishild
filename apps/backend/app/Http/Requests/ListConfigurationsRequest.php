<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class ListConfigurationsRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['number' => 'configuration_versions.number'];
    }

    protected function defaultSort(): string
    {
        return '-number';
    }

    protected function idColumn(): string
    {
        return 'configuration_versions.id';
    }
}
