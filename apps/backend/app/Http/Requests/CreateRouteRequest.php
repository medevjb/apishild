<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Environment;
use Illuminate\Foundation\Http\FormRequest;

final class CreateRouteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('editGateway', $this->environment()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return GatewayRules::routeFields(true);
    }

    public function environment(): Environment
    {
        /** @var Environment */
        return $this->route('environment');
    }

    /**
     * @return array{name: string, description: string|null, service_id: string, methods: list<string>, path_match: string, path: string, priority: int, prefix_rewrite: string|null, auth: string, jwt_issuer_id: string|null, retries: array{num_retries: int, per_try_timeout_ms: int}|null, policy_ids: list<string>}
     */
    public function payload(): array
    {
        /** @var list<string> $methods */
        $methods = array_values((array) $this->validated('methods'));

        return [
            'name' => (string) $this->validated('name'),
            'description' => is_string($d = $this->validated('description')) ? $d : null,
            'service_id' => (string) $this->validated('service_id'),
            'methods' => $methods,
            'path_match' => (string) $this->validated('path_match'),
            'path' => (string) $this->validated('path'),
            'priority' => (int) $this->validated('priority', 0),
            'prefix_rewrite' => is_string($r = $this->validated('prefix_rewrite')) ? $r : null,
            'auth' => (string) $this->validated('auth', 'none'),
            'jwt_issuer_id' => is_string($j = $this->validated('jwt_issuer_id')) ? strtolower($j) : null,
            'retries' => GatewayRules::retries($this->validated('retries')),
            'policy_ids' => GatewayRules::policyIds($this->validated('policy_ids', [])),
        ];
    }
}
