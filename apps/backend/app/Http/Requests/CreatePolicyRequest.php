<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Policies\PolicyConfig;
use App\Models\Environment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * openapi `CreatePolicyRequest`. The config is validated in depth by PolicyConfig (typed
 * error codes such as `cidr_not_canonical`), so only its presence and shape are checked here.
 */
final class CreatePolicyRequest extends FormRequest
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
        return [
            'name' => ResourceRules::name(true),
            'description' => ResourceRules::description(),
            'type' => ['required', 'string', Rule::in(PolicyConfig::TYPES)],
            'config' => ['required', 'array'],
        ];
    }

    public function environment(): Environment
    {
        /** @var Environment */
        return $this->route('environment');
    }

    /**
     * @return array{name: string, description?: string|null, type: string, config: mixed}
     */
    public function payload(): array
    {
        $data = $this->safe()->only(['name', 'description', 'type']);
        $data['config'] = $this->input('config');

        /** @var array{name: string, description?: string|null, type: string, config: mixed} */
        return $data;
    }
}
