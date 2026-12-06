<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Environment;
use Illuminate\Foundation\Http\FormRequest;

final class CreateServiceRequest extends FormRequest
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
        return GatewayRules::serviceFields(true);
    }

    public function environment(): Environment
    {
        /** @var Environment */
        return $this->route('environment');
    }

    /**
     * @return array{name: string, description?: string|null, protocol?: string, connect_timeout_ms?: int, request_timeout_ms?: int, health_check?: array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null, targets: list<array{host: string, port: int, weight?: int}>}
     */
    public function payload(): array
    {
        $data = $this->safe()->only(['name', 'description', 'protocol', 'connect_timeout_ms', 'request_timeout_ms']);

        foreach (['connect_timeout_ms', 'request_timeout_ms'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = (int) $data[$key];
            }
        }

        $data['targets'] = self::targets($this->validated('targets'));

        if ($this->exists('health_check')) {
            $data['health_check'] = GatewayRules::healthCheck($this->validated('health_check'));
        }

        /** @var array{name: string, description?: string|null, protocol?: string, connect_timeout_ms?: int, request_timeout_ms?: int, health_check?: array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null, targets: list<array{host: string, port: int, weight?: int}>} */
        return $data;
    }

    /**
     * @return list<array{host: string, port: int, weight: int}>
     */
    public static function targets(mixed $targets): array
    {
        $out = [];

        foreach (is_array($targets) ? $targets : [] as $target) {
            /** @var array{host: string, port: int|string, weight?: int|string} $target */
            $out[] = ['host' => $target['host'], 'port' => (int) $target['port'], 'weight' => (int) ($target['weight'] ?? 100)];
        }

        return $out;
    }
}
