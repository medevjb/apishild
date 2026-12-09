<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Policies\PolicyConfig;
use Illuminate\Validation\Rule;

final class ListPoliciesRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['name' => 'policies.name', 'created_at' => 'policies.created_at'];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    protected function idColumn(): string
    {
        return 'policies.id';
    }

    protected function filterRules(): array
    {
        return ['type' => ['sometimes', 'string', Rule::in(PolicyConfig::TYPES)]];
    }

    public function type(): ?string
    {
        $type = $this->validated('type');

        return is_string($type) ? $type : null;
    }

    public function filters(): array
    {
        return parent::filters() + ['type' => $this->type()];
    }
}
