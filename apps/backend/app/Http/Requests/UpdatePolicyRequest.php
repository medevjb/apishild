<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\GatewayPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdatePolicyRequest extends FormRequest
{
    private const FIELDS = ['name', 'description', 'config'];

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->policy()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ResourceRules::name(false),
            'description' => ResourceRules::description(),
            'type' => ['prohibited'],
            'config' => ['sometimes', 'array'],
            'version' => ResourceRules::version(),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach (self::FIELDS as $field) {
                    if ($this->exists($field)) {
                        return;
                    }
                }

                $validator->errors()->add('name', 'Provide at least one field to change.');
            },
        ];
    }

    public function policy(): GatewayPolicy
    {
        /** @var GatewayPolicy */
        return $this->route('policy');
    }

    /**
     * @return array{name?: string, description?: string|null, config?: mixed}
     */
    public function changes(): array
    {
        $data = $this->safe()->only(['name', 'description']);

        if ($this->exists('config')) {
            $data['config'] = $this->input('config');
        }

        /** @var array{name?: string, description?: string|null, config?: mixed} */
        return $data;
    }

    public function expectedVersion(): int
    {
        return $this->integer('version');
    }
}
