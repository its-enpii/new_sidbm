<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Platform\License;
use App\Models\Platform\Tenant;

trait IssuesTenantLicense
{
    /**
     * Terbitkan lisensi aktif di DB PLATFORM.
     *
     * Sebelumnya helper ini memakai model default (koneksi `tenant`), sehingga
     * `migrate:fresh` shard menghapus barisnya dan gate lisensi melihat tenant
     * tanpa lisensi (redirect ke /login alih-alih 403). Lisensi hidup di DB
     * platform — arahkan koneksinya secara eksplisit.
     */
    protected function issueActiveLicenseFor(Tenant|int|null $tenant = null): License
    {
        $tenantId = $tenant instanceof Tenant
            ? (int) $tenant->row_id
            : ($tenant ?? (int) $this->testTenant->row_id);

        return (new License)->setConnection('platform')->newQuery()->updateOrCreate(
            ['tenant_id' => $tenantId],
            [
                'secret_hash' => hash('sha256', random_bytes(32)),
                'is_active' => true,
                'expires_at' => now()->addYear(),
            ],
        );
    }
}
