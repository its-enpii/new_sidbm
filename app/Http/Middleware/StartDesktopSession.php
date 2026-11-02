<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optional session resolution for the desktop sync API.
 *
 * The desktop sync endpoints live in the stateless `api` middleware group, so a
 * browser session is not started for them by default. This middleware starts
 * the session (without forcing authentication) and resolves the current user
 * when a valid session cookie is present — enabling the session-based access
 * path (Opsi B). Anonymous callers simply continue with a null user and are
 * then rejected by `desktop.auth` unless they present a client credential.
 *
 * Resolution order:
 *   1. A user already attached to the request (e.g. `actingAs()` in tests).
 *   2. The user id stored in the freshly started session (real browser session).
 */
final class StartDesktopSession
{
    public function __construct(private readonly StartSession $startSession) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() !== null) {
            return $this->startSession->handle($request, $next);
        }

        return $this->startSession->handle($request, function (Request $request) use ($next): Response {
            $user = $this->resolveSessionUser($request);

            if ($user !== null) {
                $request->setUserResolver(static fn () => $user);
            }

            return $next($request);
        });
    }

    private function resolveSessionUser(Request $request): ?Authenticatable
    {
        $guard = Auth::guard('web');

        if (! $guard instanceof SessionGuard) {
            return null;
        }

        $id = $request->session()->get($guard->getName());

        if ($id === null) {
            return null;
        }

        $provider = $guard->getProvider();

        if (! $provider instanceof UserProvider) {
            return null;
        }

        return $provider->retrieveById($id);
    }
}
