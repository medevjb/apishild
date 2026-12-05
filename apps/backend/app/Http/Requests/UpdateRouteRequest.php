<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\GatewayRoute;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateRouteRequest extends FormRequest
{
    private const FIELDS = ['name', 'description', 'service_id', 'methods', 'path_match', 'path', 'priority', 'prefix_rewrite'];

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->gatewayRoute()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return GatewayRules::routeFields(false) + ['version' => ResourceRules::version()];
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

    public function gatewayRoute(): GatewayRoute
    {
        /** @var GatewayRoute */
        return $this->route('route');
    }

    /**
     * @return array<string, mixed>
     */
    public function changes(): array
    {
        $changes = $this->safe()->only(self::FIELDS);

        if (isset($changes['priority'])) {
            $changes['priority'] = (int) $changes['priority'];
        }

        if (isset($changes['methods']) && is_array($changes['methods'])) {
            $changes['methods'] = array_values($changes['methods']);
        }

        return $changes;
    }

    public function expectedVersion(): int
    {
        return $this->integer('version');
    }
}
