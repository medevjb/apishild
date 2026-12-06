<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Telemetry\TimeWindow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `from` / `to` query parameters (RFC 3339, any offset; API.md §15.2).
 *
 * @mixin FormRequest
 */
trait TimeWindowRules
{
    /**
     * @return array<string, list<string>>
     */
    protected static function timeWindowRules(): array
    {
        return [
            'from' => ['sometimes', 'string', 'max:40', 'regex:'.TimeWindow::PATTERN, 'date'],
            'to' => ['sometimes', 'string', 'max:40', 'regex:'.TimeWindow::PATTERN, 'date'],
        ];
    }

    public function fromTime(): ?CarbonImmutable
    {
        return $this->timeParameter('from');
    }

    public function toTime(): ?CarbonImmutable
    {
        return $this->timeParameter('to');
    }

    private function timeParameter(string $name): ?CarbonImmutable
    {
        $value = $this->validated($name);

        return is_string($value) ? TimeWindow::parse($value) : null;
    }
}
