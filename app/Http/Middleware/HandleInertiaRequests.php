<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Access\Services\PermissionChecker;
use App\Domain\Features\Services\FeatureAccessService;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\MemberUserLink;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Models\User;
use App\Services\OfflineAccessService;
use App\Support\UploadsDisk;
use App\Tenancy\Services\ShardConnectionManager;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);
        // Favicon shell: logo tenant hanya bila context benar-benar ter-resolve.
        View::share('tenantFaviconUrl', $this->resolveLogoPath());
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');

        return $response;
    }

    public function version(Request $request): ?string
    {
        $parts = [];
        $manifest = public_path('build/manifest.json');
        if (is_file($manifest)) {
            $parts[] = md5_file($manifest);
        }
        $envVersion = (string) env('APP_VERSION', '');
        if ($envVersion !== '') {
            $parts[] = $envVersion;
        }

        return $parts === [] ? parent::version($request) : implode('|', $parts);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        $offlineAccessData = [
            'is_enabled' => false,
            'user_id' => null,
            'current_user_allowed' => false,
        ];
        try {
            $offlineContext = app(TenantContext::class);
            if ($offlineContext->isInitialized()) {
                $offlineService = app(OfflineAccessService::class);
                $offlineTenantId = $offlineContext->id();
                $offlineAccessData['is_enabled'] = $offlineService->isEnabled($offlineTenantId);
                $offlineAccessData['user_id'] = $offlineService->userId($offlineTenantId);
                $offlineAccessData['current_user_allowed'] = $user !== null
                    && $offlineService->isUserAllowed($offlineTenantId, (int) $user->row_id);
            }
        } catch (Throwable) {
        }

        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'auth' => [
                'user' => $user ? array_merge(
                    $user->only([
                        'row_id',
                        'public_id',
                        'name',
                        'username',
                        'email',
                        'status',
                        'is_superadmin',
                        'is_regency_user',
                        'regency_code',
                        'regency_name',
                        'is_province_user',
                        'province_code',
                        'province_name',
                        'is_village_user',
                        'village_row_id',
                    ]),
                    [
                        'photo_url' => ($photoUrl = UploadsDisk::url($user->photo_path)) !== null
                            ? $photoUrl.(str_contains($photoUrl, '?') ? '&' : '?').'v='.($user->updated_at?->timestamp ?? time())
                            : null,
                    ]
                ) : null,
                'permissions' => $this->resolvePermissions($request),
                'can_use_member_portal' => $this->resolveCanUseMemberPortal($request),
                'nav_map' => config('permissions.nav_map', []),
                'impersonated_by' => $request->session()?->get('impersonated_by'),
                'impersonator_name' => $request->session()?->get('impersonator_name'),
            ],
            'flash' => $this->resolveFlash($request),
            'meta' => [
                'canonical_base' => $request->getSchemeAndHttpHost(),
            ],
            'logoPath' => $this->resolveLogoPath(),
            'assistant' => $this->resolveAssistant($request),
            'tenant' => $this->resolveTenantInfo(),
            'offline_access' => $offlineAccessData,
            'desktop' => [
                'is_desktop' => (bool) config('desktop.enabled', false),
                'app_version' => '1.0.0',
                'server_url' => config('desktop.server.url'),
                'is_offline' => (bool) config('desktop.offline', false),
            ],
        ];
    }

    /**
     * The nav sidebar hides links the user cannot open, so the permission list
     * must never be guessed. `PermissionChecker` can only read the tenant role
     * tables once the tenant shard is connected, and that normally happens in
     * the `tenant` middleware (ResolveTenant). Some Inertia responses are
     * rendered on routes that never ran it, which used to leave a tenant admin
     * looking like "no permissions" and hide its whole sidebar.
     *
     * Boot the user's own tenant context here (idempotent) so role resolution
     * is deterministic. The shard ownership + membership guards from
     * TenantResolver are reused, so a user can never read another app's shard.
     */
    private function bootTenantContextFor(?User $user): void
    {
        if ($user === null || $user->tenant_id === null) {
            return;
        }

        $context = app(TenantContext::class);
        if ($context->isInitialized()) {
            return;
        }

        $tenant = app(TenantResolver::class)->resolveForUser($user);
        $placement = $tenant->placement;
        $shard = $placement?->shard;

        if ($placement === null || $shard === null) {
            return;
        }

        app(ShardConnectionManager::class)->connect($shard);
        $context->initialize($tenant, $placement, $shard);
    }

    /**
     * Whether the sidebar may offer "Portal Saya" (`/portal`).
     *
     * The link is shown for *any* user holding `portal.self` — and a tenant
     * admin's `['*']` satisfies every permission, so the admin used to get a
     * link that always rendered 404. The controller guards the page with
     * `abort_unless($member !== null)`, so the flag must be resolved with the
     * exact same rule: the account has to own a MemberUserLink pointing at an
     * existing member. Never guess here — keep this in lockstep with
     * `PortalMemberController::index()`.
     */
    private function resolveCanUseMemberPortal(Request $request): bool
    {
        $user = $request->user();
        if ($user === null) {
            return false;
        }

        try {
            // Boot the tenant context FIRST. `PermissionChecker` can only read
            // the tenant role tables (and the member tables) once the shard is
            // connected; if it were consulted before the boot it would resolve
            // against an uninitialized context. Booting here is idempotent and
            // keeps this flag independent of the order in which `share()`
            // evaluates its array keys. Anything that throws (unresolvable
            // tenant, unreachable shard, missing tables) fails closed.
            $this->bootTenantContextFor($user);

            // A tenant admin's `['*']` satisfies every permission, so this is
            // not enough on its own — it is only the cheap first gate.
            if (! app(PermissionChecker::class)->allows($user, 'portal.self')) {
                return false;
            }

            // The decisive gate: the account must own a MemberUserLink that
            // points at a member that actually exists — the exact same rule
            // `PortalMemberController::index()` enforces with its 404. Never
            // guess here; a link the page 404s must never be offered.
            $memberRowId = MemberUserLink::query()
                ->where('user_row_id', (int) $user->row_id)
                ->value('member_row_id');

            return $memberRowId !== null
                && Member::query()->whereKey($memberRowId)->exists();
        } catch (Throwable) {
            // Fail closed: on any doubt the link is hidden rather than offered
            // as a dead end that renders 404.
            return false;
        }
    }

    private function resolvePermissions(Request $request): array
    {
        $user = $request->user();
        if ($user === null) {
            return [];
        }

        if ($user->is_superadmin === true) {
            return ['*'];
        }

        if ($user->is_province_user === true) {
            return ['province.view_reports'];
        }

        if ($user->is_regency_user === true) {
            return ['regency.view_reports'];
        }

        if ($user->is_village_user === true) {
            return [
                'village_user.access',
                'members.view',
                'members.manage',
                'groups.view',
                'groups.manage',
                'loans.view',
                'loans.propose',
                'reports.view',
            ];
        }

        try {
            // Guarantee the tenant role tables are reachable before resolving.
            $this->bootTenantContextFor($user);

            $checker = app(PermissionChecker::class);

            // Make sure the tenant's system roles exist before resolving, so a
            // freshly provisioned / repaired tenant exposes the unrestricted
            // `admin` role instead of falling through to an empty list.
            $checker->ensureSystemRoles();

            return $checker->listFor($user);
        } catch (Throwable) {
            return [];
        }
    }

    private function resolveAssistant(Request $request): array
    {
        try {
            $user = $request->user();
            $hasPermission = $user !== null
                && app(PermissionChecker::class)->allows($user, 'assistant.use');

            $tenantId = null;
            try {
                $context = app(TenantContext::class);
                if ($context->isInitialized()) {
                    $tenantId = $context->id();
                } elseif ($user?->tenant_id !== null) {
                    $tenantId = (int) $user->tenant_id;
                }
            } catch (Throwable) {
                $tenantId = $user?->tenant_id !== null ? (int) $user->tenant_id : null;
            }

            $featureEnabled = app(FeatureAccessService::class)->aiEnabled($tenantId);

            $enabled = $hasPermission && $featureEnabled;
            $gated = (! $featureEnabled) && $hasPermission;

            return [
                'enabled' => $enabled,
                'public_url' => $enabled ? url('/') : null,
                'gated' => $gated,
                'feature' => 'ai',
            ];
        } catch (Throwable) {
            return [
                'enabled' => false,
                'public_url' => null,
                'gated' => false,
                'feature' => 'ai',
            ];
        }
    }

    private function resolveFlash(Request $request): array
    {
        $session = $request->hasSession() ? $request->session() : null;
        if ($session === null) {
            return [];
        }

        $flash = [];
        foreach (['success', 'error', 'warning', 'info'] as $key) {
            $value = $session->get($key);
            if ($value !== null) {
                $flash[$key] = $value;
            }
        }

        return $flash;
    }

    private function resolveLogoPath(): ?string
    {
        try {
            $context = app(TenantContext::class);
            if (! $context->isInitialized()) {
                return null;
            }
            $profile = OrganizationProfile::query()->first(['logo_path']);
            $path = $profile?->logo_path;
            if (! is_string($path) || $path === '') {
                return null;
            }

            return UploadsDisk::url($path);
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveTenantInfo(): ?array
    {
        try {
            $context = app(TenantContext::class);
            if (! $context->isInitialized()) {
                return null;
            }
            $tenant = $context->tenant();

            return [
                'row_id' => $tenant->row_id,
                'name' => $tenant->name,
                'code' => $tenant->code,
                'is_training_mode' => (bool) ($tenant->is_training_mode ?? false),
                'training_started_at' => $tenant->training_started_at?->toIso8601String(),
            ];
        } catch (Throwable) {
            return null;
        }
    }
}
