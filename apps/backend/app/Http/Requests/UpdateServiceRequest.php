<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Service;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateServiceRequest extends FormRequest
{
    private const FIELDS = ['name', 'description', 'connect_timeout_ms', 'request_timeout_ms', 'targets', 'health_check'];

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->service()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return GatewayRules::serviceFields(false) + ['version' => ResourceRules::version()];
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

    public function service(): Service
    {
        /** @var Service */
        return $this->route('service');
    }

    /**
     * @return array{name?: string, description?: string|null, connect_timeout_ms?: int, request_timeout_ms?: int, health_check?: array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null}
     */
    public function changes(): array
    {
        $data = $this->safe()->only(['name', 'description', 'connect_timeout_ms', 'request_timeout_ms']);

        foreach (['connect_timeout_ms', 'request_timeout_ms'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = (int) $data[$key];
            }
        }

        if ($this->exists('health_check')) {
            $data['health_check'] = GatewayRules::healthCheck($this->validated('health_check'));
        }

        /** @var array{name?: string, description?: string|null, connect_timeout_ms?: int, request_timeout_ms?: int, health_check?: array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null} */
        return $data;
    }

    /**
     * @return list<array{host: string, port: int, weight: int}>|null
     */
    public function targets(): ?array
    {
        return $this->exists('targets') ? CreateServiceRequest::targets($this->validated('targets')) : null;
    }

    public function expectedVersion(): int
    {
        return $this->integer('version');
    }
}
