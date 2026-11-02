<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Desktop;

use App\Domain\Desktop\Services\UpdateManifestService;
use App\Domain\Features\Services\FeatureAccessService;
use App\Domain\Sync\Services\DesktopPushApplyService;
use App\Domain\Sync\Services\TenantSnapshotService;
use App\Http\Middleware\VerifyDesktopApiToken;
use App\Models\Platform\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class DesktopSyncController
{
    public function __construct(
        private readonly TenantSnapshotService $snapshotService,
        private readonly DesktopPushApplyService $pushService,
        private readonly TenantContext $tenantContext,
        private readonly FeatureAccessService $features,
        private readonly UpdateManifestService $updateManifest,
        private readonly TenantResolver $tenantResolver,
    ) {}

    /**
     * Full Snapshot Export for Desktop SQLite Initialization.
     */
    public function snapshot(Request $request, ?string $tenant = null): JsonResponse
    {
        $targetTenant = $this->resolveTenant($request, $tenant);
        if ($targetTenant === null) {
            return $this->tenantNotFoundResponse();
        }

        $payload = $this->snapshotService->export($targetTenant, null);

        return response()->json([
            'status' => 'success',
            'message' => 'Full tenant snapshot generated successfully.',
            ...$payload,
        ]);
    }

    public function push(Request $request, ?string $tenant = null): JsonResponse
    {
        $targetTenant = $this->resolveTenant($request, $tenant);
        if ($targetTenant === null) {
            return $this->tenantNotFoundResponse();
        }

        if ($this->updateManifest->outdated($request->header('X-App-Version'))) {
            return response()->json([
                'status' => 'error',
                'code' => 'CLIENT_OUTDATED',
                'min_supported_version' => (string) config('desktop-update.min_version'),
            ], 426);
        }

        $licenseGate = $this->licenseGate((int) $targetTenant->row_id);
        $update = $this->updateManifest->manifest((string) $request->query('current_version', ''));
        if ($licenseGate['blocked']) {
            return response()->json([
                'status' => 'blocked',
                'code' => 'LICENSE_INACTIVE',
                'message' => $licenseGate['message'],
                'invoice_number' => null,
            ], 402);
        }

        $validated = $request->validate([
            'mutations' => ['required', 'array', 'max:200'],
            'mutations.*.mutation_uuid' => ['required', 'uuid'],
            'mutations.*.table_name' => ['required', 'string', 'max:100'],
            'mutations.*.operation' => ['required', 'string', 'in:insert,update,delete'],
            'mutations.*.row_public_id' => ['required', 'integer'],
            'mutations.*.payload' => ['required', 'array'],
            'mutations.*.client_updated_at' => ['nullable', 'date'],
            'last_pulled_at' => ['nullable', 'date'],
        ]);

        $result = $this->pushService->apply(
            $targetTenant,
            $validated['mutations'],
            isset($validated['last_pulled_at']) ? (string) $validated['last_pulled_at'] : null,
        );

        return response()->json([
            'status' => 'success',
            ...$result,
        ]);
    }

    /**
     * Incremental / Delta Snapshot Export for Desktop Synchronization.
     */
    public function delta(Request $request, ?string $tenant = null): JsonResponse
    {
        $targetTenant = $this->resolveTenant($request, $tenant);
        if ($targetTenant === null) {
            return $this->tenantNotFoundResponse();
        }

        $since = (string) $request->query('since', '');
        if (trim($since) === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'The [since] query parameter (ISO8601 timestamp) is required for delta synchronization.',
            ], 422);
        }

        $payload = $this->snapshotService->export($targetTenant, $since);

        return response()->json([
            'status' => 'success',
            'message' => 'Delta tenant snapshot generated successfully.',
            ...$payload,
        ]);
    }

    /**
     * Quick status check and metadata for desktop app.
     */
    public function status(Request $request, ?string $tenant = null): JsonResponse
    {
        $targetTenant = $this->resolveTenant($request, $tenant);
        if ($targetTenant === null) {
            return $this->tenantNotFoundResponse();
        }

        $licenseGate = $this->licenseGate((int) $targetTenant->row_id);
        $update = $this->updateManifest->manifest($request->query('current_version'));

        return response()->json([
            'status' => 'success',
            'server_time' => now()->toIso8601String(),
            'app_name' => config('app.name', 'SIDBM Next'),
            'app_version' => (string) config('desktop-update.server_version'),
            'tenant' => [
                'id' => (int) $targetTenant->row_id,
                'code' => (string) $targetTenant->code,
                'name' => (string) $targetTenant->name,
                'status' => (string) $targetTenant->status,
                'district_code' => $targetTenant->district_code,
                'regency_code' => $targetTenant->regency_code,
                'regency_name' => $targetTenant->regency_name,
                'province_code' => $targetTenant->province_code,
                'shard' => $targetTenant->placement?->shard?->code,
            ],
            // Kunci `subscription` dipertahankan agar klien desktop lama tetap
            // membaca status yang sama; isinya kini keputusan LISENSI.
            'subscription' => [
                'blocked' => $licenseGate['blocked'],
                'reason' => $licenseGate['reason'],
                'invoice_number' => null,
                'message' => $licenseGate['message'],
            ],
            'update' => [
                'update_available' => $update['update_available'],
                'latest_version' => $update['latest_version'],
                'force_update' => $update['force_update'],
            ],
        ]);
    }

    /**
     * Public update/version discovery.
     *
     * This endpoint is intentionally reachable without a desktop credential so
     * the client can discover mandatory updates, but it MUST NOT disclose any
     * tenant information (no tenant identity and no tenant-scoped subscription
     * state). License gating is only exposed on the authenticated `status`
     * endpoint.
     */
    public function updateCheck(Request $request): JsonResponse
    {
        $update = $this->updateManifest->manifest($request->query('current_version'));

        return response()->json([
            ...$update,
            'subscription' => [
                'blocked' => false,
                'reason' => null,
                'message' => null,
                'invoice_number' => null,
            ],
        ]);
    }

    /**
     * Resolve *and authorize* the tenant targeted by the request.
     *
     * Authorization is mandatory: a caller must either present a valid desktop
     * client credential (scoped to its allowed tenants) or be an authenticated
     * platform user that is an active member of the requested tenant. A request
     * that merely names a tenant code is never trusted on its own.
     *
     * @throws AccessDeniedHttpException When the caller may not access the tenant.
     */
    private function resolveTenant(Request $request, ?string $routeTenant): ?Tenant
    {
        $identifier = $routeTenant
            ?? $request->header('X-Tenant-Code')
            ?? $request->query('tenant')
            ?? $request->query('tenant_id');

        $user = $request->user();
        $mode = (string) $request->attributes->get(VerifyDesktopApiToken::ATTR_MODE, $user !== null ? 'user' : '');

        // Session/user path: delegate to the canonical tenant resolver so that
        // membership (`tenant_memberships`), superadmin bypass, and per-app shard
        // ownership are enforced exactly once, in one place.
        if ($mode === 'user' && $user !== null) {
            if (is_string($identifier) && trim($identifier) !== '') {
                $trimmed = trim($identifier);

                return ctype_digit($trimmed)
                    ? $this->tenantResolver->resolveById((int) $trimmed, $user)
                    : $this->tenantResolver->resolveByCode($trimmed, $user);
            }

            if ($this->tenantContext->isInitialized()) {
                return $this->tenantContext->tenant();
            }

            return $this->tenantResolver->resolveForUser($user);
        }

        // Client-credential path (no user session). The credential is already
        // authenticated by the middleware; here we additionally enforce the
        // optional per-credential tenant allow-list and the per-app shard scope.
        $hasExplicitIdentifier = is_string($identifier) && trim($identifier) !== '';
        $candidate = $this->lookupTenant($identifier);

        // Only fall back to the ambient/assigned tenant when the caller did NOT
        // name a specific tenant. An explicit but unknown tenant code must never
        // silently resolve to some other tenant.
        if ($candidate === null && ! $hasExplicitIdentifier) {
            if ($this->tenantContext->isInitialized()) {
                $candidate = $this->tenantContext->tenant();
            } elseif ($user !== null && $user->getAttribute('tenant_id') !== null) {
                $candidate = $this->lookupTenant((string) $user->getAttribute('tenant_id'));
            }
        }

        if ($candidate === null) {
            return null;
        }

        $this->assertClientCredentialMayAccess($request, $candidate);
        $this->assertShardOwnedByRunningApp($candidate);

        return $candidate;
    }

    private function lookupTenant(mixed $identifier): ?Tenant
    {
        if (! is_string($identifier) || trim($identifier) === '') {
            return null;
        }

        $trimmed = trim($identifier);
        $query = Tenant::query()->with(['placement.shard'])->whereIn('status', ['active', 'read_only']);

        return is_numeric($trimmed)
            ? $query->where('row_id', (int) $trimmed)->first()
            : $query->where('code', $trimmed)->first();
    }

    /**
     * A desktop client credential may only reach tenants included in its
     * configured allow-list (when one is configured). An unscoped credential
     * (empty allow-list) is a server-to-server key and may reach any tenant.
     */
    private function assertClientCredentialMayAccess(Request $request, Tenant $tenant): void
    {
        /** @var array<int, string>|null $allowed */
        $allowed = $request->attributes->get(VerifyDesktopApiToken::ATTR_ALLOWED_TENANTS);

        if (is_array($allowed) && ! in_array((string) $tenant->code, $allowed, true)) {
            throw new AccessDeniedHttpException('The presented desktop credential is not permitted to access the requested tenant.');
        }
    }

    /**
     * Mirror of `TenantResolver::assertShardOwnedByRunningApp()` so credential
     * callers cannot touch another application's shard.
     */
    private function assertShardOwnedByRunningApp(Tenant $tenant): void
    {
        $appSlug = trim((string) config('tenancy.app_slug', ''));

        if ($appSlug === '') {
            return;
        }

        $ownerApp = $tenant->placement?->shard?->owner_app;

        if (! is_string($ownerApp) || trim($ownerApp) === '') {
            return;
        }

        if (strcasecmp(trim($ownerApp), $appSlug) !== 0) {
            throw new AccessDeniedHttpException('Tenant is not served by this application.');
        }
    }

    /**
     * Gerbang sinkronisasi desktop = LISENSI tenant (`FeatureAccessService`).
     *
     * BRIEF-f17-w4a: `plans`/`subscriptions` tidak lagi dibaca. Valid =
     * `licenses.tenant_id` cocok + `is_active = 1` + `expires_at > now()`.
     * Fail-closed: tanpa lisensi valid → blocked.
     *
     * @return array{blocked: bool, reason: string|null, message: string|null}
     */
    private function licenseGate(int $tenantRowId): array
    {
        if ($this->features->resolveLicense($tenantRowId)) {
            return ['blocked' => false, 'reason' => null, 'message' => null];
        }

        return [
            'blocked' => true,
            'reason' => 'license_inactive',
            'message' => 'Lisensi aplikasi untuk usaha ini tidak aktif atau sudah kedaluwarsa. Perbarui lisensi untuk melanjutkan sinkronisasi desktop.',
        ];
    }

    private function tenantNotFoundResponse(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Tenant not found. Please provide a valid tenant code or ID.',
        ], 404);
    }
}
