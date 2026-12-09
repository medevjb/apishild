<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Audit\AuditLogger;
use App\Http\Errors\ApiException;
use App\Models\User;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\SessionGuard;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Session login (ADR-0006, THREAT_MODEL T-WEB-01): throttled per (normalised email,
 * client IP) and per normalised email alone (T-WEB-08 / R-06), one generic failure for unknown email and wrong password (the session
 * guard timeboxes failures), session ID regenerated on success.
 */
final class LoginUser
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly RateLimiter $limiter,
        private readonly AtomicLoginCounter $counter,
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, string $email, string $password, bool $remember): User
    {
        $email = mb_strtolower(trim($email));
        $buckets = $this->buckets($email, (string) $request->ip());

        // Count first, then check (P5-05): the increment is atomic in the cache store, so
        // concurrent guesses cannot all pass a check made before any of them was counted.
        // Every attempt counts; a successful login clears the counters below.
        $retryAfter = 0;

        foreach ($buckets as [$key, $maxAttempts, $decay]) {
            if ($this->counter->hit($key, $decay) > $maxAttempts) {
                $retryAfter = max($retryAfter, $this->limiter->availableIn($key));
            }
        }

        if ($retryAfter > 0) {
            Log::warning('auth.login_throttled', ['email_hash' => self::emailHash($email), 'ip' => $request->ip()]);

            throw ApiException::rateLimited($retryAfter);
        }

        /** @var SessionGuard $guard */
        $guard = $this->auth->guard('web');

        if (! $guard->attempt(['email' => $email, 'password' => $password], $remember)) {
            // Failed attempts are logged, not audited (no tenant context; ADR-0012).
            Log::warning('auth.login_failed', ['email_hash' => self::emailHash($email), 'ip' => $request->ip()]);

            throw ApiException::invalidCredentials();
        }

        foreach ($buckets as [$key]) {
            $this->limiter->clear($key);
        }

        // Session fixation: issue a new session ID (and CSRF token) on privilege change.
        $request->session()->regenerate();
        $request->session()->regenerateToken();

        /** @var User $user */
        $user = $guard->user();

        $this->db->transaction(fn () => $this->audit->record(
            action: 'auth.login_succeeded',
            resourceType: 'user',
            resourceId: $user->id,
            actor: $user,
        ));

        return $user;
    }

    public static function throttleKey(string $normalisedEmail, string $ip): string
    {
        return 'login:'.hash('sha256', $normalisedEmail.'|'.$ip);
    }

    /**
     * Per-email bucket that ignores the client IP (THREAT_MODEL T-WEB-08 / R-06 fallback,
     * review P5-01): the client IP can be forged through a proxy that forwards a
     * browser-sent X-Forwarded-For, so per-IP keys alone do not bound guessing on one account.
     */
    public static function emailThrottleKey(string $normalisedEmail): string
    {
        return 'login-email:'.hash('sha256', $normalisedEmail);
    }

    /**
     * @return list<array{string, int, int}> [key, max attempts, decay seconds]
     */
    private function buckets(string $email, string $ip): array
    {
        /** @var int $perIpMax */
        $perIpMax = config('apishield.auth.login_max_attempts', 5);
        /** @var int $perIpDecay */
        $perIpDecay = config('apishield.auth.login_decay_seconds', 60);
        /** @var int $perEmailMax */
        $perEmailMax = config('apishield.auth.login_per_email_max_attempts', 10);
        /** @var int $perEmailDecay */
        $perEmailDecay = config('apishield.auth.login_per_email_decay_seconds', 900);

        return [
            [self::throttleKey($email, $ip), $perIpMax, $perIpDecay],
            [self::emailThrottleKey($email), $perEmailMax, $perEmailDecay],
        ];
    }

    private static function emailHash(string $email): string
    {
        return substr(hash('sha256', $email), 0, 16);
    }
}
