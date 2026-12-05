<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

use App\Domain\Gateway\Destinations\DestinationReason;

/**
 * One validation problem (openapi `ConfigurationProblem`).
 */
final readonly class ConfigurationProblem
{
    public function __construct(
        public string $code,
        public string $message,
        public string $resourceType,
        public string $resourceId,
        public ?string $field,
        public ?DestinationReason $reason = null,
    ) {}

    /**
     * @return array{code: string, message: string, resource_type: string, resource_id: string, field: string|null, reason?: string}
     */
    public function toArray(): array
    {
        $out = [
            'code' => $this->code,
            'message' => $this->message,
            'resource_type' => $this->resourceType,
            'resource_id' => $this->resourceId,
            'field' => $this->field,
        ];

        if ($this->reason !== null) {
            $out['reason'] = $this->reason->value;
        }

        return $out;
    }

    /**
     * Documented order: (resource_type, resource_id, field, code).
     *
     * @param  list<self>  $problems
     * @return list<self>
     */
    public static function sort(array $problems): array
    {
        usort($problems, static fn (self $a, self $b): int => [$a->resourceType, $a->resourceId, $a->field ?? '', $a->code, $a->message]
            <=> [$b->resourceType, $b->resourceId, $b->field ?? '', $b->code, $b->message]);

        return $problems;
    }
}
