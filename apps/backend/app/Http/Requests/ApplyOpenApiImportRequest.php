<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Gateway\Spec\Limits;
use App\Domain\OpenApiImport\ImportPlanner;
use App\Domain\OpenApiImport\RouteMapper;

/**
 * `POST /environments/{id}/openapi-imports/apply`: the preview's document, format and
 * prefix again, plus its digest, the target service and the selected proposal keys.
 */
final class ApplyOpenApiImportRequest extends PreviewOpenApiImportRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $name = ImportPlanner::nameRules()['name'];
        $name[0] = 'sometimes';

        return parent::rules() + [
            'document_sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'service_id' => ['required', 'string', 'max:64'],
            'routes' => ['required', 'array', 'list', 'min:1', 'max:'.Limits::ROUTES],
            'routes.*' => ['required', 'array:key,name'],
            'routes.*.key' => ['required', 'string', 'max:'.RouteMapper::MAX_KEY, 'distinct'],
            'routes.*.name' => $name,
        ];
    }

    public function digest(): string
    {
        return (string) $this->validated('document_sha256');
    }

    public function serviceId(): string
    {
        return strtolower((string) $this->validated('service_id'));
    }

    /**
     * @return list<array{key: string, name: string|null}>
     */
    public function selection(): array
    {
        $selection = [];

        foreach ((array) $this->validated('routes') as $route) {
            $route = (array) $route;
            $selection[] = [
                'key' => (string) ($route['key'] ?? ''),
                'name' => isset($route['name']) && is_string($route['name']) ? $route['name'] : null,
            ];
        }

        return $selection;
    }
}
