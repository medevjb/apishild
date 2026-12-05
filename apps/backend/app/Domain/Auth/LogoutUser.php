<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Audit\AuditLogger;
use App\Models\User;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;

/**
 * Ends the session server-side: the session record is destroyed (the old cookie can no
 * longer authenticate) and the CSRF token rotated.
 */
final class LogoutUser
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, User $user): void
    {
        $this->db->transaction(fn () => $this->audit->record(
            action: 'auth.logout',
            resourceType: 'user',
            resourceId: $user->id,
            actor: $user,
        ));

        /** @var SessionGuard $guard */
        $guard = $this->auth->guard('web');
        $guard->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
