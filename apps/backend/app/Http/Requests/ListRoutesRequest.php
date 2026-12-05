<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class ListRoutesRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['priority' => 'routes.priority', 'name' => 'routes.name', 'created_at' => 'routes.created_at'];
    }

    protected function defaultSort(): string
    {
        return '-priority';
    }

    protected function idColumn(): string
    {
        return 'routes.id';
    }

    protected function filterRules(): array
    {
        return ['service_id' => ['sometimes', 'uuid']];
    }

    public function serviceId(): ?string
    {
        $id = $this->validated('service_id');

        return is_string($id) ? strtolower($id) : null;
    }

    public function filters(): array
    {
        return parent::filters() + ['service_id' => $this->serviceId()];
    }
}
