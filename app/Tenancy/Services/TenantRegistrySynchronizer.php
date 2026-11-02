<?php

declare(strict_types=1);

namespace App\Tenancy\Services;

use App\Models\Platform\Tenant;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Copies a platform tenant into the shard `tenant_registry` as a minimum copy.
 *
 * docs/DATABASE_STRUCTURE.md §12 is explicit: the shard row's `id` MUST equal
 * `tenants.row_id` on the platform, and `code`/`name` MUST match. Everything in
 * the tenant shard hangs off this row — `tenant_sequences.tenant_id` is a
 * foreign key to it — so a mismatch breaks provisioning with confusing errors.
 *
 * Legacy shards (imported before this rule was enforced) sometimes already hold
 * a stale row that occupies the platform tenant's `id` (the row itself is the
 * tenant's slot, but its `code`/`name` still describe the imported data, e.g.
 * id=2 holding code=`legacy-2`). Such a row cannot stay where it is: `id` is the
 * primary key and belongs to the platform tenant, so the stale content is
 * *moved* to a free archive id (`legacy-{old id}`) and the canonical payload is
 * written at `id = tenants.row_id`. We never delete rows.
 *
 * A second legacy shape is an orphan that collides on the unique `code` while
 * sitting at a different id; that one is archived in place by renaming its code.
 *
 * The repair path is deterministic — there is nothing to retry — so it runs a
 * single pass and surfaces the real cause when it cannot complete.
 */
final class TenantRegistrySynchronizer
{
    /** Prefix used when archiving a stale registry row. */
    private const LEGACY_CODE_PREFIX = 'legacy-';

    public function sync(Tenant $tenant, ?string $schemaVersion = null): RegistrySyncResult
    {
        $connection = DB::connection((string) config('tenancy.tenant_connection', 'tenant'));
        $tenantId = (int) $tenant->row_id;
        $code = (string) $tenant->code;
        $repairedLegacy = false;

        $existing = $connection->table('tenant_registry')->where('id', $tenantId)->first();

        $payload = $this->payload($tenant, $schemaVersion);

        try {
            $connection->transaction(function () use ($connection, $tenantId, $existing, $tenant, $payload): void {
                // The slot at `id = tenants.row_id` is held by stale content that
                // is not this tenant. `id` belongs to the platform tenant, so copy
                // the stale content to a free archive id (the slot's children, e.g.
                // `roles`, `tenant_sequences`, keep referencing the slot) and let
                // the canonical payload overwrite the slot below.
                if ($existing !== null && ! $this->matches($existing, $tenant)) {
                    $this->relocateRow($connection, $tenantId, $existing);
                }

                $connection->table('tenant_registry')->updateOrInsert(['id' => $tenantId], $payload);
            });

            if ($existing !== null && ! $this->matches($existing, $tenant)) {
                $repairedLegacy = true;
            }
        } catch (\Throwable $exception) {
            // Surviving legacy shape: a different row (different id) still holds
            // this tenant's unique `code` (and/or `public_id`). Archive it once so
            // the canonical row can be written; then retry a single time.
            if (! $this->archiveCodeCollisions($connection, $code, $tenantId)) {
                throw $exception;
            }

            $repairedLegacy = true;

            try {
                $connection->table('tenant_registry')->updateOrInsert(['id' => $tenantId], $payload);
            } catch (\Throwable $retryException) {
                throw new RuntimeException(
                    "Unable to synchronize tenant [{$code}] (id={$tenantId}) into the shard tenant_registry: "
                    .$retryException->getMessage(),
                    0,
                    $retryException,
                );
            }
        }

        // Post-condition (docs §12): id=tenantId now holds the canonical row.
        $written = $connection->table('tenant_registry')->where('id', $tenantId)->first();
        if ($written === null || ! $this->matches($written, $tenant)) {
            throw new RuntimeException(
                "Unable to synchronize tenant [{$code}] (id={$tenantId}): the shard tenant_registry row "
                .'does not match the platform tenant after the write.',
            );
        }

        return new RegistrySyncResult($tenantId, $existing === null, $repairedLegacy);
    }

    /**
     * Ensure the canonical row exists and matches the platform tenant.
     *
     * Returns the sync result, or `null` when the row still cannot be written.
     */
    public function ensurePresent(Tenant $tenant): ?RegistrySyncResult
    {
        try {
            return $this->sync($tenant);
        } catch (\Throwable) {
            return null;
        }
    }

    private function matches(object $row, Tenant $tenant): bool
    {
        return (string) $row->code === (string) $tenant->code
            && (string) $row->name === (string) $tenant->name;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Tenant $tenant, ?string $schemaVersion): array
    {
        return [
            'public_id' => (string) $tenant->public_id,
            'code' => (string) $tenant->code,
            'name' => (string) $tenant->name,
            'district_code' => $this->districtCode($tenant),
            'map_latitude' => $tenant->map_latitude,
            'map_longitude' => $tenant->map_longitude,
            'map_zoom' => $tenant->map_zoom,
            'status' => (string) $tenant->status,
            'schema_version' => $schemaVersion ?? $this->previousSchemaVersion((int) $tenant->row_id),
            'synced_at' => now(),
            'created_at' => $tenant->created_at ?? now(),
            'updated_at' => now(),
        ];
    }

    private function previousSchemaVersion(int $tenantId): ?string
    {
        $value = DB::connection((string) config('tenancy.tenant_connection', 'tenant'))
            ->table('tenant_registry')
            ->where('id', $tenantId)
            ->value('schema_version');

        return is_string($value) ? $value : null;
    }

    private function districtCode(Tenant $tenant): ?string
    {
        $value = $tenant->district_code;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Move a stale row out of the platform tenant's `id` without deleting it:
     * insert a copy at a free archive id with a free archive code
     * (`legacy-{old id}` or the next free variant) and a NULL unique
     * `district_code`. The tenant slot itself is NOT deleted: its children
     * (`roles`, `tenant_sequences`, ...) reference it by id and the caller
     * overwrites its content with the canonical payload right after.
     *
     * @param  object  $existing  the stale row currently occupying $tenantId
     */
    private function relocateRow(ConnectionInterface $connection, int $tenantId, object $existing): void
    {
        $archiveId = $this->nextArchiveId($connection, $tenantId);

        // CACAT B fix: `tenant_registry.code` is UNIQUE and the row at
        // $tenantId is still live, so the archive copy cannot be inserted while
        // that row keeps its `legacy-*` code — the insert would collide with it.
        // Release the old code FIRST by renaming the tenant slot to a
        // guaranteed-free temporary marker; the canonical payload overwrites the
        // slot immediately afterwards.
        $temporary = $this->temporaryCode($connection, $tenantId);

        if (array_key_exists('code', (array) $existing)) {
            $connection->table('tenant_registry')->where('id', $tenantId)->update([
                'code' => $temporary,
                'updated_at' => now(),
            ]);
        }

        // Now the field is clear of the moved row's code, so a code that no
        // *other* surviving row holds is genuinely free for the archive copy.
        $archive = (array) $existing;
        $archive['id'] = $archiveId;
        $archive['code'] = $this->archiveCodeForMovedRow(
            $connection,
            $tenantId,
            (string) ($existing->code ?? ''),
        );
        $archive['updated_at'] = now();

        // Unique columns must not survive the copy: clear them so the archived
        // row never collides with a live row or with another archive. `public_id`
        // is NOT NULL, so it gets a fresh placeholder instead of being dropped.
        if (array_key_exists('public_id', $archive)) {
            $archive['public_id'] = (string) Str::ulid();
        }
        if ($connection->getSchemaBuilder()->hasColumn('tenant_registry', 'district_code')) {
            $archive['district_code'] = null;
        }

        $connection->table('tenant_registry')->insert($archive);
    }

    /**
     * A temporary `code` for the tenant slot that no surviving row can hold, so
     * renaming the moved row never trips the unique index.
     */
    private function temporaryCode(ConnectionInterface $connection, int $tenantId): string
    {
        $base = self::LEGACY_CODE_PREFIX.'tmp-'.$tenantId;
        $candidate = $base;

        $suffix = 0;
        while ($connection->table('tenant_registry')->where('code', $candidate)->exists()) {
            $suffix++;
            $candidate = $base.'-'.$suffix;
        }

        return $candidate;
    }

    /**
     * The final archive code for a row being moved out of the tenant slot.
     *
     * Unlike {@see freeArchiveCode()} this is evaluated AFTER the tenant slot has
     * been renamed away from its old code, so a code that is free for the moved
     * row is free for the archive row too. The order is deterministic:
     *   1. keep the row's own code when it is ALREADY an archive marker
     *      (`legacy-*`) and still free — re-running sync does not churn a
     *      completed archive (idempotency);
     *   2. `legacy-{original id}` when free;
     *   3. `legacy-{original id}-{n}` for the smallest n >= 2 that is free.
     */
    private function archiveCodeForMovedRow(
        ConnectionInterface $connection,
        int $originalId,
        string $currentCode,
    ): string {
        if ($currentCode !== ''
            && str_starts_with($currentCode, self::LEGACY_CODE_PREFIX)
            && $this->archiveCodeIsFree($connection, $currentCode, $originalId)) {
            return $currentCode;
        }

        $base = self::LEGACY_CODE_PREFIX.$originalId;
        if ($this->archiveCodeIsFree($connection, $base, $originalId)) {
            return $base;
        }

        $suffix = 2;
        do {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        } while (! $this->archiveCodeIsFree($connection, $candidate, $originalId));

        return $candidate;
    }

    /**
     * A `legacy-{id}` archive code that is not already in use by another row.
     *
     * The natural marker is `legacy-{original id}`, but a previous run (or an
     * earlier archive) may already hold that code on a *different* row — the
     * `tenant_registry.code` unique index would then reject the copy. We must
     * therefore resolve a code that is genuinely free before inserting, and we
     * never overwrite the row that already owns the natural marker.
     *
     * Resolution order (deterministic and stable across runs):
     *   1. the row being moved keeps its own code when that code is still
     *      unique to it — re-running sync does not churn a completed archive;
     *   2. `legacy-{original id}` when it is free;
     *   3. `legacy-{original id}-{n}` for the smallest n >= 2 that is free.
     *
     * @param  string  $currentCode  the code the row currently carries (may be '')
     */
    private function freeArchiveCode(
        ConnectionInterface $connection,
        int $originalId,
        string $currentCode = '',
    ): string {
        // A previous successful move already renamed this row; keep it stable.
        if ($currentCode !== '' && $this->archiveCodeIsFree($connection, $currentCode, $originalId)) {
            return $currentCode;
        }

        $base = self::LEGACY_CODE_PREFIX.$originalId;
        if ($this->archiveCodeIsFree($connection, $base, $originalId)) {
            return $base;
        }

        $suffix = 2;
        do {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        } while (! $this->archiveCodeIsFree($connection, $candidate, $originalId));

        return $candidate;
    }

    /**
     * Whether `$code` is free for the row at `$rowId`.
     *
     * CACAT A fix: a code counts as free only when no row *other than the row
     * that will carry it* holds it. The row being relocated is a NEW row at a
     * different id, so testing "every row except the old id" wrongly reports a
     * code as free while its real owner (the still-live row at that old id) keeps
     * holding it. Excluding the future owner's id is the correct rule: the
     * caller is responsible for having released any row that still owns `$code`.
     */
    private function archiveCodeIsFree(ConnectionInterface $connection, string $code, int $rowId): bool
    {
        if ($code === '') {
            return false;
        }

        return $connection->table('tenant_registry')
            ->where('code', $code)
            ->where('id', '!=', $rowId)
            ->doesntExist();
    }

    /**
     * Find an id that is free for the moved row. `legacy-{original id}` is kept
     * as the code marker even when the physical id has to differ.
     */
    private function nextArchiveId(ConnectionInterface $connection, int $originalId): int
    {
        if ($connection->table('tenant_registry')->where('id', $originalId)->doesntExist()) {
            return $originalId;
        }

        $maxId = (int) $connection->table('tenant_registry')->max('id');

        return max($originalId, $maxId) + 1;
    }

    /**
     * Archive any other row still holding this tenant's unique `code` so the
     * canonical row can be written. Returns true when at least one was archived.
     */
    private function archiveCodeCollisions(ConnectionInterface $connection, string $code, int $tenantId): bool
    {
        $orphanIds = $connection->table('tenant_registry')
            ->where('code', $code)
            ->where('id', '!=', $tenantId)
            ->orderBy('id')
            ->pluck('id');

        foreach ($orphanIds as $orphanId) {
            $this->archiveRow($connection, (int) $orphanId);
        }

        return $orphanIds->isNotEmpty();
    }

    /**
     * Archive one registry row in place so it no longer collides: rename its
     * `code` and null its unique `district_code`. Never deletes the row.
     */
    private function archiveRow(ConnectionInterface $connection, int $rowId): void
    {
        $update = [];

        if ($connection->getSchemaBuilder()->hasColumn('tenant_registry', 'district_code')) {
            $update['district_code'] = null;
        }

        // Rename to a marker that no other row holds: the natural `legacy-{id}`
        // may already be taken by an earlier archive, and the unique `code`
        // index would otherwise reject the update.
        $current = $connection->table('tenant_registry')->where('id', $rowId)->value('code');
        $update['code'] = $this->freeArchiveCode($connection, $rowId, is_string($current) ? $current : '');
        $update['updated_at'] = now();

        $connection->table('tenant_registry')->where('id', $rowId)->update($update);
    }
}
