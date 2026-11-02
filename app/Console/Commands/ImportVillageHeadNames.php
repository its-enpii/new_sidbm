<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Migration\Support\LegacyConnection;
use App\Models\Platform\Tenant;
use App\Models\Tenant\OrganizationUnit;
use App\Models\Tenant\VillageNaming;
use App\Tenancy\Services\TenantSequenceService;
use App\Tenancy\Services\TenantWorkbench;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * TTD-5: import legacy `desa.kades` (kepala desa/dusun) into
 * organization_units.village_head_name for the target tenant.
 *
 * KNOWN LIMITATION: organization_units has NO `village_head_title` column.
 * The sebutan (kepala desa/dusun) lives in village_namings.village_head_name,
 * referenced by organization_units.village_naming_id — so sebutan is applied
 * through that existing FK, never by adding a column here.
 *
 * Idempotent: a village is only written when its current value differs.
 */
final class ImportVillageHeadNames extends Command
{
    /** Legacy desa.sebutan → sebutan label. Anything else defaults to Kepala Desa. */
    private const SEBUTAN_LABELS = [
        1 => 'Kepala Desa',
        4 => 'Kepala Dusun',
    ];

    private const DEFAULT_LABEL = 'Kepala Desa';

    protected $signature = 'sidbm:import-village-heads
        {--tenant= : Tenant code or row ID}
        {--host= : Legacy DB host (default env LEGACY_DB_HOST)}
        {--port= : Legacy DB port (default env LEGACY_DB_PORT)}
        {--database= : Legacy DB name (default env LEGACY_DB_DATABASE)}
        {--user= : Legacy DB user (default env LEGACY_DB_USERNAME)}
        {--password= : Legacy DB password (default env LEGACY_DB_PASSWORD)}';

    protected $description = 'Import legacy village_head_name (kades) and sebutan from siupk_sidbm.desa into organization_units.';

    public function handle(
        TenantWorkbench $workbench,
        LegacyConnection $legacy,
        TenantSequenceService $sequences,
    ): int {
        $tenant = $this->resolveTenant((string) $this->option('tenant'));
        if ($tenant === null) {
            $this->error('Tenant not found. Pass --tenant=<code|id>.');

            return self::FAILURE;
        }

        $this->applyLegacyOverrides();

        try {
            return $workbench->run($tenant, function (Tenant $tenant) use ($legacy, $sequences): int {
                if (! $legacy->tableExists('desa')) {
                    throw new RuntimeException('Legacy table [desa] not found on the legacy connection.');
                }

                $rows = $legacy->select(
                    'SELECT nama_desa, kades, sebutan FROM desa WHERE kd_kec = ?',
                    ['33.15.06'],
                );

                /** @var array<string, object> $byName */
                $byName = [];
                foreach ($rows as $row) {
                    $name = self::normalize((string) ($row->nama_desa ?? ''));
                    if ($name !== '') {
                        $byName[$name] = $row;
                    }
                }

                $units = OrganizationUnit::query()
                    ->where('tenant_id', (int) $tenant->row_id)
                    ->where('type', 'village')
                    ->get(['row_id', 'name', 'village_head_name', 'village_naming_id']);

                $updated = 0;
                $skipped = 0;
                $missing = [];
                $warnings = [];

                /** @var array<string, int> $namingByLabel */
                $namingByLabel = [];

                DB::connection((string) config('tenancy.tenant_connection', 'tenant'))->transaction(function () use (
                    $units, $byName, &$updated, &$skipped, &$missing, &$warnings,
                    $namingByLabel, $tenant, $sequences
                ): void {
                    foreach ($units as $unit) {
                        $key = self::normalize((string) $unit->name);
                        $legacyRow = $byName[$key]
                            ?? $byName[preg_replace('/^desa\s+/', '', $key)]
                            ?? null;

                        if ($legacyRow === null) {
                            $skipped++;
                            $missing[] = (string) $unit->name;

                            continue;
                        }

                        $kades = trim((string) ($legacyRow->kades ?? ''));
                        if ($kades === '') {
                            $skipped++;
                            $warnings[] = "{$unit->name}: legacy kades empty";

                            continue;
                        }

                        $label = self::SEBUTAN_LABELS[(int) ($legacyRow->sebutan ?? 0)] ?? self::DEFAULT_LABEL;

                        if (! isset($namingByLabel[$label])) {
                            $namingByLabel[$label] = $this->ensureVillageNaming($label, $tenant, $sequences);
                        }
                        $namingId = $namingByLabel[$label];

                        $changes = [];
                        if ((string) ($unit->village_head_name ?? '') !== $kades) {
                            $changes['village_head_name'] = $kades;
                        }
                        if ((int) ($unit->village_naming_id ?? 0) !== $namingId) {
                            $changes['village_naming_id'] = $namingId;
                        }

                        if ($changes === []) {
                            $skipped++;

                            continue;
                        }

                        OrganizationUnit::query()
                            ->where('row_id', (int) $unit->row_id)
                            ->update([...$changes, 'updated_at' => now()]);

                        $updated++;
                    }
                });

                $this->info("Updated: {$updated}");
                $this->info("Skipped: {$skipped} (no legacy match or already up-to-date)");
                if ($missing !== []) {
                    $this->line('  No legacy desa match: '.implode(', ', $missing));
                }
                foreach ($warnings as $warning) {
                    $this->warn("  {$warning}");
                }
                $this->newLine();
                $this->warn('Note: organization_units has no village_head_title column; sebutan (Kepala Desa/Kepala Dusun) is stored via village_naming_id → village_namings.village_head_name.');

                return self::SUCCESS;
            });
        } catch (\Throwable $e) {
            $this->error("Import failed: {$e->getMessage()}");
            throw $e;

            return self::FAILURE;
        }
    }

    private function ensureVillageNaming(string $label, Tenant $tenant, TenantSequenceService $sequences): int
    {
        $existing = VillageNaming::query()
            ->where('tenant_id', (int) $tenant->row_id)
            ->where('village_head_name', $label)
            ->orderBy('row_id')
            ->value('row_id');

        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) VillageNaming::query()->create([
            'id' => $sequences->next('village_namings'),
            'code' => 'village-'.substr(sha1($label), 0, 8),
            'village_name' => str_contains($label, 'Dusun') ? 'Dusun' : 'Desa',
            'village_head_name' => $label,
            'is_active' => true,
        ])->row_id;
    }

    private function applyLegacyOverrides(): void
    {
        $map = [
            'host' => 'host',
            'port' => 'port',
            'database' => 'database',
            'user' => 'username',
            'password' => 'password',
        ];

        foreach ($map as $option => $configKey) {
            $value = $this->option($option);
            if (is_string($value) && $value !== '') {
                config()->set("database.connections.legacy.{$configKey}", $value);
            }
        }

        DB::purge('legacy');
    }

    private function resolveTenant(string $value): ?Tenant
    {
        if ($value === '') {
            return null;
        }

        return Tenant::query()
            ->with('placement.shard')
            ->when(
                ctype_digit($value),
                fn ($query) => $query->whereKey((int) $value),
                fn ($query) => $query->where('code', $value),
            )
            ->first();
    }

    private static function normalize(string $value): string
    {
        $value = strtolower(trim(preg_replace('/\s+/', ' ', $value) ?? $value));

        return $value;
    }
}
