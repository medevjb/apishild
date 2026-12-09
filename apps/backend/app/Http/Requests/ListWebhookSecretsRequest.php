<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

/**
 * openapi listWebhookSecrets: limit, cursor and a status filter; sorted `-created_at`.
 */
final class ListWebhookSecretsRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['created_at' => 'webhook_secrets.created_at'];
    }

    protected function defaultSort(): string
    {
        return '-created_at';
    }

    protected function idColumn(): string
    {
        return 'webhook_secrets.id';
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
