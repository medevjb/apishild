<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Telemetry\TimeWindow;
use Illuminate\Validation\Rule;

/**
 * GET /organizations/{organization}/audit-logs (openapi listAuditLogs). No default window;
 * when both bounds are given, `from` < `to` and at most 366 days apart.
 */
final class ListAuditLogsRequest extends ListRequest
{
    use TimeWindowRules;

    public const MAX_DAYS = 366;

    public const ACTION_PATTERN = '/^[a-z_]+\.[a-z_]+(,[a-z_]+\.[a-z_]+){0,9}$/';

    protected function sortExpressions(): array
    {
        return ['occurred_at' => 'audit_logs.occurred_at'];
    }

    protected function defaultSort(): string
    {
        return '-occurred_at';
    }

    protected function idColumn(): string
    {
        return 'audit_logs.id';
    }

    protected function filterRules(): array
    {
        return self::timeWindowRules() + [
            'actor_user_id' => ['sometimes', 'uuid'],
            'actor_type' => ['sometimes', 'string', Rule::in(['user', 'system'])],
            'action' => ['sometimes', 'string', 'max:1010', 'regex:'.self::ACTION_PATTERN],
            'resource_type' => ['sometimes', 'string', 'max:60', 'regex:/^[a-z_]{1,60}$/'],
            'resource_id' => ['sometimes', 'uuid'],
            'environment_id' => ['sometimes', 'uuid'],
        ];
    }

    public function uuidFilter(string $name): ?string
    {
        $value = $this->validated($name);

        return is_string($value) ? strtolower($value) : null;
    }

    public function stringFilter(string $name): ?string
    {
        $value = $this->validated($name);

        return is_string($value) ? $value : null;
    }

    /**
     * @return list<string>|null
     */
    public function actions(): ?array
    {
        $value = $this->stringFilter('action');

        return $value === null ? null : array_values(array_unique(explode(',', $value)));
    }

    /**
     * @return array{from: string|null, to: string|null}
     */
    public function window(): array
    {
        $from = $this->fromTime();
        $to = $this->toTime();

        if ($from !== null && $to !== null) {
            TimeWindow::checked($from, $to, self::MAX_DAYS);
        }

        return [
            'from' => $from === null ? null : TimeWindow::exact($from),
            'to' => $to === null ? null : TimeWindow::exact($to),
        ];
    }

    public function filters(): array
    {
        return [
            'window' => $this->window(),
            'actor_user_id' => $this->uuidFilter('actor_user_id'),
            'actor_type' => $this->stringFilter('actor_type'),
            'action' => $this->actions(),
            'resource_type' => $this->stringFilter('resource_type'),
            'resource_id' => $this->uuidFilter('resource_id'),
            'environment_id' => $this->uuidFilter('environment_id'),
        ];
    }
}
