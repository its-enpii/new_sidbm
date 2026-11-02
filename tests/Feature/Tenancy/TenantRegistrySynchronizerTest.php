<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Models\Platform\Tenant;
use App\Tenancy\Services\TenantRegistrySynchronizer;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Regression cover for BRIEF 19.
 *
 * Legacy shards hold a stale row at `id = tenants.row_id` whose `code` is
 * `legacy-{id}` — this is the real sidbm_shard_local shape (id=2 holding
 * `legacy-2` / `PT Maju Jaya`). Two defects used to make sync fail:
 *
 *  A. `archiveCodeIsFree()` excluded the row that actually held the code, so the
 *     relocated copy reused a code that was still live → duplicate UNIQUE entry.
 *  B. `relocateRow()` inserted the archive BEFORE releasing the old code, so the
 *     still-live tenant slot collided on `tenant_registry.code`.
 *
 * The fix releases the old code first (temporary marker), inserts the archive at
 * a genuinely free code, then lets the canonical payload overwrite the slot.
 * The slot row itself is never deleted: children (`roles`, `tenant_sequences`)
 * reference it by id.
 */
final class TenantRegistrySynchronizerTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_legacy_code_held_by_tenant_slot_is_relocated_not_duplicated(): void
    {
        $tenantId = (int) $this->testTenant->row_id;

        // Real shape: the tenant slot itself carries `legacy-{id}` and imported
        // content; nobody else holds that code.
        DB::connection('tenant')->table('tenant_registry')->where('id', $tenantId)->update([
            'code' => 'legacy-'.$tenantId,
            'name' => 'PT Maju Jaya',
            'public_id' => '01M33D4FRA814D8THCKXAZEE4Y',
            'updated_at' => now(),
        ]);

        // A child row referencing the slot (mirrors `roles.tenant_id`).
        DB::connection('tenant')->table('roles')->insert([
            'tenant_id' => $tenantId,
            'id' => 1,
            'code' => 'administrator',
            'name' => 'Administrator',
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = app(TenantRegistrySynchronizer::class)->sync($this->testTenant);

        self::assertTrue($result->repairedLegacy);

        $slot = DB::connection('tenant')->table('tenant_registry')->where('id', $tenantId)->first();
        self::assertNotNull($slot, 'The tenant slot must not be deleted.');
        self::assertSame($this->testTenant->code, $slot->code);
        self::assertSame($this->testTenant->name, $slot->name);

        // The old content survives at a different id with a UNIQUE archive code.
        $archive = DB::connection('tenant')->table('tenant_registry')
            ->where('id', '!=', $tenantId)
            ->where('name', 'PT Maju Jaya')
            ->first();

        self::assertNotNull($archive, 'Legacy row must be preserved (no data loss).');
        self::assertSame('legacy-'.$tenantId, $archive->code);
        self::assertNotSame($tenantId, (int) $archive->id);

        // No duplicate codes were produced.
        $duplicates = DB::connection('tenant')->table('tenant_registry')
            ->select('code')
            ->groupBy('code')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('code');
        self::assertCount(0, $duplicates);

        // The child row still points at the (now canonical) tenant slot.
        self::assertSame(1, DB::connection('tenant')->table('roles')->where('tenant_id', $tenantId)->count());
    }

    public function test_sync_is_idempotent_and_does_not_pile_up_archives(): void
    {
        $tenantId = (int) $this->testTenant->row_id;

        DB::connection('tenant')->table('tenant_registry')->where('id', $tenantId)->update([
            'code' => 'legacy-'.$tenantId,
            'name' => 'PT Maju Jaya',
            'updated_at' => now(),
        ]);

        $registry = app(TenantRegistrySynchronizer::class);
        $registry->sync($this->testTenant);
        $registry->sync($this->testTenant);
        $registry->sync($this->testTenant);

        self::assertSame(1, DB::connection('tenant')->table('tenant_registry')
            ->where('name', 'PT Maju Jaya')->count(), 'Repeated sync must not create more archives.');

        $slot = DB::connection('tenant')->table('tenant_registry')->where('id', $tenantId)->first();
        self::assertSame($this->testTenant->code, $slot->code);
    }

    public function test_archive_code_suffixes_when_natural_marker_is_taken(): void
    {
        $tenantId = (int) $this->testTenant->row_id;

        // The slot holds an imported code that is NOT the natural marker, while
        // other rows already own `legacy-{id}` and `legacy-{id}-2`.
        DB::connection('tenant')->table('tenant_registry')->where('id', $tenantId)->update([
            'code' => 'imported-'.$tenantId,
            'name' => 'PT Maju Jaya',
            'updated_at' => now(),
        ]);

        DB::connection('tenant')->table('tenant_registry')->insert([
            'id' => $tenantId + 100,
            'public_id' => '01AAAAAAAAAAAAAAAAAAAAAAAA',
            'code' => 'legacy-'.$tenantId,
            'name' => 'Earlier Archive',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('tenant')->table('tenant_registry')->insert([
            'id' => $tenantId + 101,
            'public_id' => '01BBBBBBBBBBBBBBBBBBBBBBBB',
            'code' => 'legacy-'.$tenantId.'-2',
            'name' => 'Earlier Archive 2',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = app(TenantRegistrySynchronizer::class)->sync($this->testTenant);

        self::assertTrue($result->repairedLegacy);

        $slot = DB::connection('tenant')->table('tenant_registry')->where('id', $tenantId)->first();
        self::assertSame($this->testTenant->code, $slot->code);

        $archive = DB::connection('tenant')->table('tenant_registry')
            ->where('name', 'PT Maju Jaya')->first();

        self::assertNotNull($archive);
        self::assertSame('legacy-'.$tenantId.'-3', $archive->code);

        // Earlier archives are untouched.
        self::assertSame('Earlier Archive', DB::connection('tenant')->table('tenant_registry')
            ->where('id', $tenantId + 100)->value('name'));
        self::assertSame('Earlier Archive 2', DB::connection('tenant')->table('tenant_registry')
            ->where('id', $tenantId + 101)->value('name'));
    }

    public function test_matching_row_is_left_alone(): void
    {
        $tenantId = (int) $this->testTenant->row_id;

        $result = app(TenantRegistrySynchronizer::class)->sync($this->testTenant);

        self::assertFalse($result->repairedLegacy);
        self::assertSame(1, DB::connection('tenant')->table('tenant_registry')->count());
        self::assertSame($this->testTenant->code, DB::connection('tenant')
            ->table('tenant_registry')->where('id', $tenantId)->value('code'));
    }
}
