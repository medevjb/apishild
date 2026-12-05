<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

final class RequestId
{
    public const HEADER = 'X-Request-Id';

    public const ATTRIBUTE = 'request_id';

    public const PATTERN = '/^[A-Za-z0-9._-]{8,64}$/';

    public static function fromHeader(?string $value): string
    {
        if ($value !== null && preg_match(self::PATTERN, $value) === 1) {
            return $value;
        }

        return (string) Str::uuid7();
    }

    /**
     * The current request's ID, or null outside an HTTP request (console, queue).
     */
    public static function current(): ?string
    {
        $id = Context::get('request_id');

        return is_string($id) ? $id : null;
    }
}
