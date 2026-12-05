<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/**
 * CSRF protection that is never bypassed, not even while running the test suite,
 * so the CSRF behaviour the dashboard relies on is exercised by feature tests.
 */
final class VerifyCsrfToken extends PreventRequestForgery
{
    /**
     * @return bool
     */
    protected function runningUnitTests()
    {
        return false;
    }
}
