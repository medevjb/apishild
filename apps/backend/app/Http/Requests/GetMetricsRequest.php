<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Telemetry\MetricsWindow;
use App\Domain\Telemetry\TimeWindow;
use App\Http\Errors\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /environments/{environment}/metrics (openapi getEnvironmentMetrics, API.md §15.5).
 */
final class GetMetricsRequest extends FormRequest
{
    use TimeWindowRules;

    public const MAX_DAYS = 30;

    public const RANGES = ['15m' => 900, '1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::timeWindowRules() + [
            'range' => ['sometimes', 'string', Rule::in(array_keys(self::RANGES))],
            'granularity' => ['sometimes', 'string', Rule::in(array_keys(MetricsWindow::GRANULARITIES))],
            'group_by' => ['sometimes', 'string', Rule::in(['none', 'route', 'status_class'])],
            'route_id' => ['sometimes', 'uuid'],
        ];
    }

    public function groupBy(): string
    {
        $value = $this->validated('group_by');

        return is_string($value) ? $value : 'none';
    }

    public function routeId(): ?string
    {
        $value = $this->validated('route_id');

        return is_string($value) ? strtolower($value) : null;
    }

    /**
     * `from` and `to` together (≤ 30 days apart), else the `range` preset ending now
     * (default 1h). Only one of `from`/`to` → 422 invalid_time_range.
     */
    public function metricsWindow(): MetricsWindow
    {
        $from = $this->fromTime();
        $to = $this->toTime();

        if (($from === null) !== ($to === null)) {
            $missing = $from === null ? 'from' : 'to';

            throw ApiException::invalidTimeRange($missing, 'Give both "from" and "to", or use "range".', self::MAX_DAYS);
        }

        if ($from === null || $to === null) {
            $range = $this->validated('range');
            $to = CarbonImmutable::now('UTC');
            $from = $to->subSeconds(self::RANGES[is_string($range) ? $range : '1h']);
        }

        $granularity = $this->validated('granularity');

        return MetricsWindow::resolve(TimeWindow::checked($from, $to, self::MAX_DAYS), is_string($granularity) ? $granularity : null);
    }
}
