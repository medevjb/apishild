<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

final class ListApiKeysRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['created_at' => 'api_keys.created_at'];
    }

    protected function defaultSort(): string
    {
        return '-created_at';
    }

    protected function idColumn(): string
    {
        return 'api_keys.id';
    }

    protected function filterRules(): array
    {
        return ['status' => ['sometimes', 'string', Rule::in(['active', 'expired', 'revoked'])]];
    }

    public function status(): ?string
    {
        $status = $this->validated('status');

        return is_string($status) ? $status : null;
    }

    public function filters(): array
    {
        return parent::filters() + ['status' => $this->status()];
    }
}
