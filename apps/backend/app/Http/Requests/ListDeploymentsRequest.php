<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

final class ListDeploymentsRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['queued_at' => 'configuration_deployments.queued_at'];
    }

    protected function defaultSort(): string
    {
        return '-queued_at';
    }

    protected function idColumn(): string
    {
        return 'configuration_deployments.id';
    }

    protected function filterRules(): array
    {
        return ['state' => ['sometimes', 'string', Rule::in(['queued', 'writing', 'observing', 'applied', 'failed', 'superseded'])]];
    }

    public function state(): ?string
    {
        $state = $this->validated('state');

        return is_string($state) ? $state : null;
    }

    public function filters(): array
    {
        return parent::filters() + ['state' => $this->state()];
    }
}
