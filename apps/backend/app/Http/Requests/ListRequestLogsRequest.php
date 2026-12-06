<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Telemetry\TimeWindow;
use App\Support\Pagination\Cursor;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

/**
 * GET /environments/{environment}/request-logs (openapi listRequestLogs, API.md §15.2–15.3).
 * The window defaults to the last 24 h, spans at most 31 days, and is bound into the cursor
 * so later pages reuse it instead of a moving "now".
 */
final class ListRequestLogsRequest extends ListRequest
{
    use TimeWindowRules;

    public const MAX_DAYS = 31;

    public const STATUS_CLASSES = ['1xx' => 1, '2xx' => 2, '3xx' => 3, '4xx' => 4, '5xx' => 5, 'none' => 0];

    public const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'CONNECT', 'OPTIONS', 'TRACE', 'PATCH', 'OTHER'];

    private ?TimeWindow $window = null;

    protected function sortExpressions(): array
    {
        return ['occurred_at' => 'request_logs.occurred_at'];
    }

    protected function defaultSort(): string
    {
        return '-occurred_at';
    }

    protected function idColumn(): string
    {
        return 'request_logs.id';
    }

    protected function filterRules(): array
    {
        return self::timeWindowRules() + [
            'route_id' => ['sometimes', 'uuid'],
            'service_id' => ['sometimes', 'uuid'],
            'consumer_id' => ['sometimes', 'uuid'],
            'request_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', 'integer', 'min:0', 'max:599'],
            'status_class' => ['sometimes', 'string', Rule::in(array_keys(self::STATUS_CLASSES))],
            'method' => ['sometimes', 'string', Rule::in(self::METHODS)],
            'min_duration_ms' => ['sometimes', 'integer', 'min:0', 'max:300000'],
        ];
    }

    public function uuidFilter(string $name): ?string
    {
        $value = $this->validated($name);

        return is_string($value) ? strtolower($value) : null;
    }

    public function status(): ?int
    {
        return $this->has('status') ? $this->integer('status') : null;
    }

    public function statusClass(): ?int
    {
        $value = $this->validated('status_class');

        return is_string($value) ? self::STATUS_CLASSES[$value] : null;
    }

    public function loggedMethod(): ?string
    {
        $value = $this->validated('method');

        return is_string($value) ? $value : null;
    }

    public function minDurationMs(): ?int
    {
        return $this->has('min_duration_ms') ? $this->integer('min_duration_ms') : null;
    }

    /**
     * Explicit from/to win; otherwise the window carried by the cursor; otherwise the last
     * 24 h (a missing `to` is now, a missing `from` is `to − 24 h`).
     */
    public function window(): TimeWindow
    {
        if ($this->window !== null) {
            return $this->window;
        }

        $from = $this->fromTime();
        $to = $this->toTime();

        if ($from === null && $to === null && ($cursor = $this->cursor()) !== null) {
            $context = Cursor::peekContext($cursor);

            if (isset($context['from'], $context['to']) && preg_match(TimeWindow::PATTERN, $context['from']) === 1 && preg_match(TimeWindow::PATTERN, $context['to']) === 1) {
                $from = TimeWindow::parse($context['from']);
                $to = TimeWindow::parse($context['to']);
            }
        }

        $to ??= CarbonImmutable::now('UTC');
        $from ??= $to->subDay();

        return $this->window = TimeWindow::checked($from, $to, self::MAX_DAYS);
    }

    /**
     * @return array{from: string, to: string}
     */
    public function windowContext(): array
    {
        $window = $this->window();

        return ['from' => TimeWindow::exact($window->from), 'to' => TimeWindow::exact($window->to)];
    }

    public function filters(): array
    {
        return [
            'window' => $this->windowContext(),
            'route_id' => $this->uuidFilter('route_id'),
            'service_id' => $this->uuidFilter('service_id'),
            'consumer_id' => $this->uuidFilter('consumer_id'),
            'request_id' => $this->uuidFilter('request_id'),
            'status' => $this->status(),
            'status_class' => $this->statusClass(),
            'method' => $this->loggedMethod(),
            'min_duration_ms' => $this->minDurationMs(),
        ];
    }
}
