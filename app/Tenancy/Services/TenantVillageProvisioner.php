<?php

declare(strict_types=1);

namespace App\Tenancy\Services;

use App\Models\Platform\Tenant;
use App\Models\Tenant\OrganizationUnit;
use App\Models\Tenant\VillageNaming;
use App\Services\RegionalCodeApi;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Provision `organization_units` (type='village') for a freshly created tenant.
 *
 * The village `code` follows the convention used by existing data:
 * `<district_code><4-digit sequence>` (e.g. district 320101 → 3201012001…
 * is the BPS kd_desa form; the regional API, when reachable, returns the real
 * kd_desa codes, otherwise we synthesise `<district_code>0001..`).
 *
 * Idempotent: running twice never duplicates rows — villages are matched by
 * (tenant_id, code) and only created when missing.
 */
final readonly class TenantVillageProvisioner
{
    /**
     * Sample village names used when the regional API is unreachable, so a new
     * tenant still gets named, usable villages for the kelompok → pinjaman flow.
     */
    private const FALLBACK_NAMES = [
        'Desa Sukamaju',
        'Desa Makmur',
        'Desa Sejahtera',
        'Desa Ceria',
        'Desa Mandiri',
    ];

    public function __construct(
        private RegionalCodeApi $regionalApi,
        private TenantContext $context,
        private TenantSequenceService $sequences,
    ) {}

    /**
     * @param  int|null  $count  Maximum village rows to ensure. When null, all
     *                           villages reported by the regional API (or the
     *                           full sample set) are provisioned.
     * @return int Number of villages ensured for this tenant (created+existing, capped by $count).
     */
    public function provision(Tenant $tenant, ?int $count = null): int
    {
        if (! $this->context->isInitialized() || $this->context->id() !== (int) $tenant->row_id) {
            throw new RuntimeException('Tenant context is not initialized for village provisioning.');
        }

        $villages = $this->resolveVillages((string) $tenant->district_code, $count);

        $namingId = $this->ensureVillageNaming();

        return DB::connection((string) config('tenancy.tenant_connection', 'tenant'))
            ->transaction(function () use ($villages, $namingId): int {
                foreach ($villages as $village) {
                    $existing = OrganizationUnit::query()
                        ->villages()
                        ->where('code', $village['code'])
                        ->first();

                    $attributes = [
                        'name' => $village['name'],
                        'village_naming_id' => $namingId,
                        'is_active' => true,
                    ];

                    if ($existing === null) {
                        OrganizationUnit::query()->create([
                            ...$attributes,
                            'id' => $this->sequences->next('organization_units'),
                            'code' => $village['code'],
                            'type' => 'village',
                            'parent_row_id' => null,
                        ]);
                    } else {
                        // Idempotent re-run: refresh only presentation fields,
                        // never touch id/type/parent.
                        $existing->update($attributes);
                    }
                }

                return count($villages);
            });
    }

    /**
     * Resolve the village list for a district.
     *
     * Prefers real villages from the regional API, then tops up with the
     * deterministic sample set so a caller-requested count is always met and
     * the result never contains duplicate codes.
     *
     * @return list<array{code: string, name: string}>
     */
    private function resolveVillages(string $districtCode, ?int $count): array
    {
        $districtCode = trim($districtCode);
        $candidates = [];

        if (preg_match('/^\d{6}$/', $districtCode) === 1) {
            try {
                $remote = $this->regionalApi->villages($districtCode);

                // Guard against a misbehaving API returning codes from another district.
                $candidates = array_values(array_filter(
                    $remote,
                    static fn (array $v): bool => str_starts_with((string) $v['code'], $districtCode),
                ));
            } catch (\Throwable) {
                $candidates = [];
            }
        }

        foreach ($this->sampleVillages($districtCode) as $sample) {
            $candidates[] = $sample;
        }

        // Dedupe by code, preserving first-seen (API) names.
        $seen = [];
        $villages = [];
        foreach ($candidates as $village) {
            $code = (string) $village['code'];
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;
            $villages[] = ['code' => $code, 'name' => (string) $village['name']];
        }

        $limit = $count !== null ? max(1, $count) : count($villages);

        return array_slice($villages, 0, $limit);
    }

    /**
     * Deterministic sample villages for a district (or a neutral placeholder
     * district when the tenant has none) following the `<district><0001>` rule.
     *
     * @return list<array{code: string, name: string}>
     */
    private function sampleVillages(string $districtCode): array
    {
        $prefix = preg_match('/^\d{6}$/', $districtCode) === 1 ? $districtCode : '000000';

        $villages = [];
        foreach (self::FALLBACK_NAMES as $index => $name) {
            $villages[] = [
                'code' => $prefix.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT),
                'name' => $name,
            ];
        }

        return $villages;
    }

    private function ensureVillageNaming(): int
    {
        $namingId = VillageNaming::query()->active()->orderBy('row_id')->value('row_id');

        if ($namingId !== null) {
            return (int) $namingId;
        }

        return (int) VillageNaming::query()->create([
            'id' => $this->sequences->next('village_namings'),
            'code' => 'village',
            'village_name' => 'Desa',
            'village_head_name' => 'Kepala Desa',
            'is_active' => true,
        ])->row_id;
    }
}
