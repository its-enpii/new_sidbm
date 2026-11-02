<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyDesktopApiToken
{
    /**
     * Request attribute holding the resolved authentication mode:
     * `client` when a valid desktop client credential was presented,
     * `user` when an authenticated platform session/user was detected.
     */
    public const ATTR_MODE = 'desktop.auth.mode';

    /**
     * Request attribute holding the tenant codes the presented client
     * credential is allowed to synchronize (null = unrestricted server key).
     *
     * @var string
     */
    public const ATTR_ALLOWED_TENANTS = 'desktop.auth.allowed_tenants';

    public function handle(Request $request, Closure $next): Response
    {
        if (config('services.desktop.enabled', true) === false) {
            return response()->json([
                'status' => 'error',
                'message' => 'Desktop synchronization API is currently disabled.',
            ], 403);
        }

        $configuredKey = (string) config('services.desktop.api_key', '');
        $providedKey = $this->extractToken($request);

        // Authentication path A: a valid desktop client credential (Bearer /
        // X-Desktop-Key / X-API-Key) that matches the configured secret. The
        // credential may be scoped to a subset of tenants via the configured
        // allow-list; when scoped, cross-tenant requests are rejected downstream.
        if ($configuredKey !== '' && $providedKey !== '' && hash_equals($configuredKey, $providedKey)) {
            $request->attributes->set(self::ATTR_MODE, 'client');
            $request->attributes->set(self::ATTR_ALLOWED_TENANTS, $this->allowedTenants());

            return $next($request);
        }

        // Authentication path B: an authenticated platform user (web session).
        // Tenant membership is still enforced downstream by the tenant resolver;
        // being logged in does NOT grant access to arbitrary tenants.
        $user = $request->user();
        if ($user !== null) {
            $request->attributes->set(self::ATTR_MODE, 'user');
            $request->attributes->set(self::ATTR_ALLOWED_TENANTS, null);

            return $next($request);
        }

        // No usable client credential and no authenticated session: deny.
        // There is deliberately no development bypass — an empty/unset key must
        // never silently open tenant data to anonymous callers.
        return response()->json([
            'status' => 'error',
            'message' => 'Unauthorized. A valid Desktop Sync API token or an authenticated session is required.',
        ], 401);
    }

    private function extractToken(Request $request): string
    {
        $bearer = (string) $request->bearerToken();
        if ($bearer !== '') {
            return trim($bearer);
        }

        $headerKey = (string) ($request->header('X-Desktop-Key') ?? $request->header('X-API-Key') ?? '');
        if ($headerKey !== '') {
            return trim($headerKey);
        }

        return '';
    }

    /**
     * Tenant codes a client credential may synchronize.
     *
     * The allow-list is derived from `services.desktop.allowed_tenants`
     * (comma-separated `DESKTOP_SYNC_TENANTS`). When empty, the credential is
     * treated as an unrestricted server-to-server key (e.g. the platform's own
     * background sync worker) and is allowed to reach any tenant — the caller is
     * still fully authenticated, so this never exposes data to anonymous callers.
     *
     * @return array<int, string>|null
     */
    private function allowedTenants(): ?array
    {
        $configured = config('services.desktop.allowed_tenants');

        if (is_string($configured)) {
            $configured = array_filter(array_map('trim', explode(',', $configured)), static fn (string $v): bool => $v !== '');
        }

        if (! is_array($configured) || $configured === []) {
            return null;
        }

        return array_values(array_map('strval', $configured));
    }
}
