<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Terminates the user's other sessions after a password change — on purpose,
 * not by accident. The guard rehashes the password with a new random salt,
 * which invalidates every other device's stored `password_hash_web`; this
 * device then rotates its session id and stores the fresh hash so the person
 * who just changed the password stays signed in.
 */
final class PasswordSessionRevoker
{
    /**
     * Revoke other devices and keep the current session valid.
     *
     * Must run while the auth guard still points at the user and before the
     * session is invalidated for any other reason.
     */
    public static function revokeOtherSessions(string $plainPassword, ?Request $request = null): void
    {
        $guard = Auth::guard('web');

        if (! $guard->check()) {
            return;
        }

        if ($guard->user()?->getAuthPassword() === null) {
            return;
        }

        // Throws if the password does not match; callers pass the freshly set one.
        $guard->logoutOtherDevices($plainPassword);

        $request ??= request();

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $user = $guard->user()?->fresh();
        $passwordHash = $user?->getAuthPassword();

        if ($passwordHash !== null && $request->hasSession()) {
            if (method_exists($guard, 'hashPasswordForCookie')) {
                $passwordHash = $guard->hashPasswordForCookie($passwordHash);
            }

            // `getName()` is the session guard key ('login_web_<sha1>'), not the
            // guard name; AuthenticateSession reads 'password_hash_'.$defaultGuard.
            $request->session()->put('password_hash_'.Auth::getDefaultDriver(), $passwordHash);
        }
    }
}
