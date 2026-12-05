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
 * client IP), one generic failure for unknown email and wrong password (the session
 * guard timeboxes failures), session ID regenerated on success.
 */
final class LoginUser
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly RateLimiter $limiter,
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, string $email, string $password, bool $remember): User
    {
        $email = mb_strtolower(trim($email));
        $key = self::throttleKey($email, (string) $request->ip());
        /** @var int $maxAttempts */
        $maxAttempts = config('apishield.auth.login_max_attempts', 5);
        /** @var int $decay */
        $decay = config('apishield.auth.login_decay_seconds', 60);

        if ($this->limiter->tooManyAttempts($key, $maxAttempts)) {
            Log::warning('auth.login_throttled', ['email_hash' => self::emailHash($email), 'ip' => $request->ip()]);

            throw ApiException::rateLimited($this->limiter->availableIn($key));
        }

        /** @var SessionGuard $guard */
        $guard = $this->auth->guard('web');

        if (! $guard->attempt(['email' => $email, 'password' => $password], $remember)) {
            $this->limiter->hit($key, $decay);

            // Failed attempts are logged, not audited (no tenant context; ADR-0012).
            Log::warning('auth.login_failed', ['email_hash' => self::emailHash($email), 'ip' => $request->ip()]);

            throw ApiException::invalidCredentials();
        }

        $this->limiter->clear($key);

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

    private static function emailHash(string $email): string
    {
        return substr(hash('sha256', $email), 0, 16);
    }
}
