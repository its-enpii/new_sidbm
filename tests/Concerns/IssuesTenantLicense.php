<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Platform\License;
use App\Models\Platform\Tenant;

/**
 * BRIEF-f17-w3: gerbang `subscription.active` = LISENSI valid. Fixture test
 * yang menembus middleware rute web tenant harus menerbitkan lisensi aktif
 * untuk tenant uji (fail-closed bila tidak ada).
 *
 * BRIEF-f17-w4a: `licenses.tenant_id` UNIQUE → penerbitan WAJIB idempoten.
 * Test yang sengaja menguji penolakan tanpa lisensi boleh mencabutnya pada
 * baris yang sama (`is_active = false`) — jangan membuat baris kedua.
 */
trait IssuesTenantLicense
{
    protected function issueActiveLicenseFor(Tenant|int|null $tenant = null): License
    {
        $tenantId = $tenant instanceof Tenant
            ? (int) $tenant->row_id
            : ($tenant ?? (int) $this->testTenant->row_id);

        return License::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            [
                'secret_hash' => hash('sha256', random_bytes(32)),
                'is_active' => true,
                'expires_at' => now()->addYear(),
            ],
        );
    }
}
