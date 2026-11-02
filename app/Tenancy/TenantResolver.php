<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class TenantResolver
{
    public function resolveByCode(string $code, ?Authenticatable $user = null): Tenant
    {
        $tenant = Tenant::query()->with(['placement.shard'])
            ->where('code', $code)->whereIn('status', ['active', 'read_only'])->first();

        if ($tenant === null) {
            throw (new ModelNotFoundException)->setModel(Tenant::class, [$code]);
        }

        return $this->validateTenantAccess($tenant, $user);
    }

    public function resolveByHost(string $host, ?Authenticatable $user = null): Tenant
    {
        $normalizedHost = strtolower(trim(explode(':', $host)[0]));

        $candidates = Tenant::query()->with(['placement.shard'])
            ->whereIn('status', ['active', 'read_only'])
            ->get()
            ->filter(fn (Tenant $candidate): bool => $candidate->matchesHost($normalizedHost));

        // Beberapa tenant (satu per aplikasi) boleh berbagi host lokal
        // (localhost/127.0.0.1). Pilih tenant yang shard-nya dimiliki app ini
        // supaya sidbm tidak pernah menyentuh shard milik akubumdes, dll.
        $tenant = $candidates->first(fn (Tenant $candidate): bool => $this->tenantOwnedByRunningApp($candidate))
            ?? $candidates->first();

        // host.docker.internal: tool callbacks from orchestrator container -> host SIDBM
        $localTenant = (string) config('tenancy.local_tenant', '');
        $localHosts = ['localhost', '127.0.0.1', '::1', 'host.docker.internal'];
        if ($tenant === null && $localTenant !== '' && in_array($normalizedHost, $localHosts, true)) {
            $tenant = Tenant::query()->with(['placement.shard'])->where('code', $localTenant)
                ->whereIn('status', ['active', 'read_only'])->first();
        }

        if ($tenant === null) {
            throw new AccessDeniedHttpException('Tenant could not be resolved from the request host.');
        }

        return $this->validateTenantAccess($tenant, $user);
    }

    public function resolveForUser(Authenticatable $user): Tenant
    {
        $tenant = Tenant::query()->with(['placement.shard'])->find($user->getAttribute('tenant_id'));

        // Multi-app lokal: satu user dev bisa dipakai lintas aplikasi yang
        // berbagi `company_platform`. Bila tenant yang tercatat di user duduk
        // di shard milik aplikasi LAIN, cari tenant yang shard-nya milik app ini
        // melalui keanggotaan user. Tanpa langkah ini sidbm akan menyajikan
        // shard aplikasi lain (mis. `akubumdes_shard_local`) dan meledak 500.
        if ($tenant !== null && ! $this->tenantOwnedByRunningApp($tenant)) {
            $owned = $this->ownedTenantForUser($user);

            if ($owned !== null) {
                return $this->validateTenantAccess($owned, $user);
            }
        }

        if ($tenant === null) {
            $owned = $this->ownedTenantForUser($user);

            if ($owned !== null) {
                return $this->validateTenantAccess($owned, $user);
            }

            throw new AccessDeniedHttpException('User has no valid tenant assignment.');
        }

        return $this->validateTenantAccess($tenant, $user);
    }

    public function resolveById(int $tenantId, ?Authenticatable $user = null): Tenant
    {
        $tenant = Tenant::query()->with(['placement.shard'])->whereKey($tenantId)
            ->whereIn('status', ['active', 'read_only', 'migrating'])->firstOrFail();

        return $user !== null ? $this->validateTenantAccess($tenant, $user) : $tenant;
    }

    /**
     * Whether the tenant's shard belongs to the application currently running.
     *
     * Sumber kebenaran: `database_shards.owner_app` = `tenancy.app_slug`.
     * Untuk shard lama yang belum punya `owner_app`, dipakai kecocokan endpoint
     * (host/port/nama database) terhadap koneksi tenant milik app ini — logika
     * yang sama dengan `sidbm:bootstrap-local` saat memilih shard lokal.
     *
     * Bila `app_slug` kosong (control-plane/admin) atau shard tidak diketahui,
     * dianggap true agar tetap kompatibel.
     */
    public function tenantOwnedByRunningApp(Tenant $tenant): bool
    {
        $appSlug = trim((string) config('tenancy.app_slug', ''));

        if ($appSlug === '') {
            return true;
        }

        $shard = $tenant->placement?->shard;

        if ($shard === null) {
            return true;
        }

        $ownerApp = $shard->getAttribute('owner_app');

        if (is_string($ownerApp) && trim($ownerApp) !== '') {
            return strcasecmp(trim($ownerApp), $appSlug) === 0;
        }

        return $this->shardMatchesAppEndpoint($shard);
    }

    /**
     * True bila shard menunjuk database koneksi tenant milik app ini.
     *
     * Nama database adalah penanda paling andal dan stabil: shard aplikasi
     * memakai nama per-app (`sidbm_shard_magelang`, `akubumdes_shard_local`, …).
     * Host/port sengaja TIDAK dibandingkan karena nilai host sering berbeda
     * antar konteks (mis. alias `mysql` di container vs `127.0.0.1` di runtime
     * atau basis data uji) tanpa mengubah kepemilikan shard.
     */
    private function shardMatchesAppEndpoint(object $shard): bool
    {
        $database = trim((string) config('database.connections.tenant.database', ''));

        if ($database === '') {
            return true;
        }

        $shardDatabase = trim((string) $shard->getAttribute('database_name'));

        if ($shardDatabase === '') {
            return false;
        }

        return strcasecmp($shardDatabase, $database) === 0;
    }

    /**
     * Tenant milik app ini yang diikuti (membership aktif) oleh user, bila ada.
     */
    private function ownedTenantForUser(Authenticatable $user): ?Tenant
    {
        if (trim((string) config('tenancy.app_slug', '')) === '') {
            return null;
        }

        $tenantIds = TenantMembership::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('status', 'active')
            ->pluck('tenant_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($tenantIds === []) {
            return null;
        }

        return Tenant::query()->with(['placement.shard'])
            ->whereIn('row_id', $tenantIds)
            ->whereIn('status', ['active', 'read_only'])
            ->get()
            ->first(fn (Tenant $candidate): bool => $this->tenantOwnedByRunningApp($candidate));
    }

    private function validateTenantAccess(Tenant $tenant, ?Authenticatable $user): Tenant
    {
        if ($tenant->placement === null || $tenant->placement->shard === null) {
            throw new AccessDeniedHttpException('Tenant has no active shard placement.');
        }

        // Shard dipilih berdasarkan aplikasi yang menjalankan, bukan sekadar
        // tenant_id. Bila tenant duduk di shard milik aplikasi lain, tenant
        // tidak boleh dilayani di sini — jika tidak, shard aplikasi lain akan
        // tersentuh (mis. sidbm membaca akubumdes_shard_local) dan skema yang
        // tak ada di sana akan error.
        $this->assertShardOwnedByRunningApp($tenant);

        if ($user === null) {
            return $tenant;
        }

        // Platform superadmin: bypass tenant membership gate so they can manage
        // onboarding / setup screens (saldo awal, import master data) against
        // any tenant they choose via the admin UI.
        if ((bool) ($user->getAttribute('is_superadmin') ?? false) === true) {
            return $tenant;
        }

        $assignedTenantId = $user->getAttribute('tenant_id');
        $hasMembership = $tenant->memberships()->where('user_id', $user->getAuthIdentifier())
            ->where('status', 'active')->exists();

        // Keanggotaan aktif adalah sumber wewenang: user yang ber-membership
        // boleh mengakses tenant walau kolom `users.tenant_id` masih menunjuk
        // tenant lain (kasus user dev bersama lintas aplikasi). Bila user tidak
        // punya membership DAN tenant_id-nya berbeda, tolak.
        if (! $hasMembership && $assignedTenantId !== null && (int) $assignedTenantId !== (int) $tenant->row_id) {
            throw new AccessDeniedHttpException('You do not have access to this tenant.');
        }

        if (! $hasMembership) {
            throw new AccessDeniedHttpException('You do not have access to this tenant.');
        }

        if ($assignedTenantId === null || (int) $assignedTenantId !== (int) $tenant->row_id) {
            $user->forceFill(['tenant_id' => $tenant->row_id])->saveQuietly();
        }

        return $tenant;
    }

    /**
     * Pastikan shard tenant dimiliki aplikasi yang sedang berjalan.
     *
     * Scoping hanya aktif bila `tenancy.app_slug` diisi (via env APP_SLUG).
     * Aplikasi control-plane (admin) tidak mengisinya sehingga tetap dapat
     * mengelola tenant lintas-owner.
     */
    private function assertShardOwnedByRunningApp(Tenant $tenant): void
    {
        if (! $this->tenantOwnedByRunningApp($tenant)) {
            throw new AccessDeniedHttpException(
                'Tenant is not served by this application.'
            );
        }
    }
}
