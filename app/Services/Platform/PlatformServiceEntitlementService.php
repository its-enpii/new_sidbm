<?php

declare(strict_types=1);

namespace App\Services\Platform;

use App\Support\Applications\ApplicationSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Auto-entitlement layanan platform (`holding`, `website`).
 *
 * Aturan produk (verbatim owner):
 *   - Holding dan website builder TIDAK ADA billing — keduanya fasilitas
 *     tambahan, bukan produk berbayar (tidak pernah dijual sebagai paket /
 *     lisensi / invoice, tidak muncul di monitor pendapatan).
 *   - Tenant mendapat `website` ketika memiliki MINIMAL 1 aplikasi business.
 *   - Tenant mendapat `holding` ketika memiliki LEBIH DARI 1 aplikasi business.
 *
 * Service ini menyelaraskan baris `tenant_applications` untuk slug layanan
 * platform tersebut. Sifatnya:
 *   - IDEMPOTEN: `updateOrInsert` by `(tenant_id, application_id)`.
 *   - TIDAK PERNAH menghapus baris; holding yang tak lagi memenuhi syarat
 *     hanya dinonaktifkan (`is_active = false`), website tetap selama >= 1.
 *   - TIDAK PERNAH menyentuh baris aplikasi business.
 *   - `expired_at` NULL (fasilitas permanen, bukan lisensi berkala).
 *
 * Semua akses memakai query builder platform (tanpa model `Application`).
 */
final class PlatformServiceEntitlementService
{
    public const SLUG_HOLDING = 'holding';

    public const SLUG_WEBSITE = 'website';

    public function syncForTenant(int $tenantRowId): void
    {
        $businessCount = $this->activeBusinessApplicationCount($tenantRowId);

        if ($businessCount >= 1) {
            $this->grant($tenantRowId, self::SLUG_WEBSITE);
        }

        if ($businessCount > 1) {
            $this->grant($tenantRowId, self::SLUG_HOLDING);
        } else {
            $this->revoke($tenantRowId, self::SLUG_HOLDING);
        }
    }

    /**
     * Jumlah aplikasi business AKTIF milik tenant. Query builder + fallback
     * defensif bila kolom `type` belum ada (slug NOT IN platform-service).
     */
    private function activeBusinessApplicationCount(int $tenantRowId): int
    {
        if ($tenantRowId <= 0 || ! $this->hasTenantApplicationMapping()) {
            return 0;
        }

        try {
            $query = DB::connection(ApplicationSchema::connection())
                ->table('tenant_applications as ta')
                ->join('applications as a', 'a.id', '=', 'ta.application_id')
                ->where('ta.tenant_id', $tenantRowId);

            if (Schema::connection(ApplicationSchema::connection())->hasColumn('tenant_applications', 'is_active')) {
                $query->where(function ($inner): void {
                    $inner->where('ta.is_active', true)->orWhereNull('ta.is_active');
                });
            }

            if (ApplicationSchema::hasApplicationTypeColumn()) {
                $query->where('a.type', ApplicationSchema::TYPE_BUSINESS_APP);
            } else {
                $query->whereNotIn('a.slug', ApplicationSchema::PLATFORM_SERVICE_SLUGS);
            }

            return (int) $query->distinct()->count('ta.application_id');
        } catch (Throwable) {
            return 0;
        }
    }

    private function hasTenantApplicationMapping(): bool
    {
        if (! ApplicationSchema::hasApplicationsTable()) {
            return false;
        }

        try {
            $schema = Schema::connection(ApplicationSchema::connection());

            return $schema->hasTable('tenant_applications')
                && $schema->hasColumn('tenant_applications', 'tenant_id')
                && $schema->hasColumn('tenant_applications', 'application_id');
        } catch (Throwable) {
            return false;
        }
    }

    private function grant(int $tenantRowId, string $slug): void
    {
        $application = $this->applicationBySlug($slug);

        if ($application === null) {
            return;
        }

        $values = $this->baseValues($tenantRowId, (int) $application->id);
        $values['is_active'] = true;

        if ($this->hasColumn('instance_url')) {
            $values['instance_url'] = (string) ($application->base_url ?? '');
        }

        $this->upsert($tenantRowId, (int) $application->id, $values);
    }

    private function revoke(int $tenantRowId, string $slug): void
    {
        $application = $this->applicationBySlug($slug);

        if ($application === null) {
            return;
        }

        $values = ['is_active' => false, 'updated_at' => now()];

        try {
            DB::connection(ApplicationSchema::connection())
                ->table('tenant_applications')
                ->where('tenant_id', $tenantRowId)
                ->where('application_id', (int) $application->id)
                ->update($values);
        } catch (Throwable) {
            // Mapping belum tersedia: tidak ada yang perlu dinonaktifkan.
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function upsert(int $tenantRowId, int $applicationId, array $values): void
    {
        $connection = ApplicationSchema::connection();

        $existing = DB::connection($connection)
            ->table('tenant_applications')
            ->where('tenant_id', $tenantRowId)
            ->where('application_id', $applicationId)
            ->exists();

        if (! $existing && $this->hasColumn('expired_at')) {
            $values['expired_at'] = null;
        }

        if (! $existing && $this->hasColumn('created_at')) {
            $values['created_at'] = now();
        }

        DB::connection($connection)->table('tenant_applications')->updateOrInsert(
            ['tenant_id' => $tenantRowId, 'application_id' => $applicationId],
            $values,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function baseValues(int $tenantRowId, int $applicationId): array
    {
        $values = [
            'tenant_id' => $tenantRowId,
            'application_id' => $applicationId,
            'updated_at' => now(),
        ];

        if ($this->hasColumn('expired_at')) {
            $values['expired_at'] = null;
        }

        return $values;
    }

    private function applicationBySlug(string $slug): ?object
    {
        if (! ApplicationSchema::hasApplicationsTable()) {
            return null;
        }

        try {
            return DB::connection(ApplicationSchema::connection())
                ->table('applications')
                ->where('slug', $slug)
                ->first(['id', 'base_url']);
        } catch (Throwable) {
            return null;
        }
    }

    private function hasColumn(string $column): bool
    {
        try {
            return Schema::connection(ApplicationSchema::connection())
                ->hasColumn('tenant_applications', $column);
        } catch (Throwable) {
            return false;
        }
    }
}
