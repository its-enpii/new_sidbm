<?php

declare(strict_types=1);

namespace App\Tenancy\Services;

use App\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final readonly class TenantSequenceService
{
    public function __construct(
        private TenantContext $context,
    ) {}

    public function next(string $sequenceName): int
    {
        $sequenceName = trim($sequenceName);

        if ($sequenceName === '') {
            throw new InvalidArgumentException('Sequence name cannot be empty.');
        }

        $connection = DB::connection((string) config('tenancy.tenant_connection', 'tenant'));
        $tenantId = $this->context->id();

        return $connection->transaction(function (ConnectionInterface $db) use ($tenantId, $sequenceName): int {
            $this->ensureRegistryRow($db, $tenantId);
            $this->ensureSequenceRow($db, $tenantId, $sequenceName, 1);

            $sequence = $db->table('tenant_sequences')
                ->where('tenant_id', $tenantId)
                ->where('sequence_name', $sequenceName)
                ->lockForUpdate()
                ->first();

            if ($sequence === null) {
                // Last resort after a self-healing insert + retry: never crash the
                // page. Surface a controlled, actionable error instead of a raw 500.
                throw new RuntimeException(
                    "Unable to initialize sequence [{$sequenceName}] for tenant [{$tenantId}]. "
                    .'Ensure the tenant registry row and the tenant_sequences row exist in the shard.',
                );
            }

            $nextValue = (int) $sequence->next_value;

            $db->table('tenant_sequences')
                ->where('tenant_id', $tenantId)
                ->where('sequence_name', $sequenceName)
                ->update([
                    'next_value' => $nextValue + 1,
                    'updated_at' => now(),
                ]);

            return $nextValue;
        }, 5);
    }

    public function initializeAtLeast(string $sequenceName, int $nextValue): void
    {
        if ($nextValue < 1) {
            throw new InvalidArgumentException('Next sequence value must be at least 1.');
        }

        $connection = DB::connection((string) config('tenancy.tenant_connection', 'tenant'));
        $tenantId = $this->context->id();

        $connection->transaction(function (ConnectionInterface $db) use ($tenantId, $sequenceName, $nextValue): void {
            $this->ensureRegistryRow($db, $tenantId);
            $this->ensureSequenceRow($db, $tenantId, $sequenceName, $nextValue);

            $sequence = $db->table('tenant_sequences')
                ->where('tenant_id', $tenantId)
                ->where('sequence_name', $sequenceName)
                ->lockForUpdate()
                ->first();

            if ($sequence === null) {
                throw new RuntimeException(
                    "Unable to initialize sequence [{$sequenceName}] for tenant [{$tenantId}]. "
                    .'Ensure the tenant registry row and the tenant_sequences row exist in the shard.',
                );
            }

            if ((int) $sequence->next_value < $nextValue) {
                $db->table('tenant_sequences')
                    ->where('tenant_id', $tenantId)
                    ->where('sequence_name', $sequenceName)
                    ->update([
                        'next_value' => $nextValue,
                        'updated_at' => now(),
                    ]);
            }
        }, 5);
    }

    /**
     * Make sure the shard `tenant_registry` holds the row that
     * `tenant_sequences.tenant_id` references. Without it the INSERT below is
     * rejected by the foreign key, `insertOrIgnore` silently drops the row, and
     * every local-id lookup blows up with an obscure 500.
     */
    private function ensureRegistryRow(ConnectionInterface $db, int $tenantId): void
    {
        if (! $db->getSchemaBuilder()->hasTable('tenant_registry')) {
            return;
        }

        if ($db->table('tenant_registry')->where('id', $tenantId)->exists()) {
            return;
        }

        $tenant = $this->context->tenant();

        try {
            $db->table('tenant_registry')->insertOrIgnore([
                'id' => $tenantId,
                'public_id' => (string) $tenant->public_id,
                'code' => (string) $tenant->code,
                'name' => (string) $tenant->name,
                'status' => (string) ($tenant->status ?? 'active'),
                'schema_version' => null,
                'synced_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable) {
            // Fall through: the synchronizer below is the authoritative repair path.
        }

        if ($db->table('tenant_registry')->where('id', $tenantId)->exists()) {
            return;
        }

        // Deeper repair (archive legacy collisions, etc.) via the canonical path.
        app(TenantRegistrySynchronizer::class)->sync($tenant);
    }

    /**
     * Insert-or-ignore the sequence row and verify it is actually there.
     *
     * `insertOrIgnore` can report success while writing nothing (FK violations,
     * duplicate primary key, …). An explicit `updateOrInsert` guarantees the row
     * exists regardless of the earlier failure mode.
     */
    private function ensureSequenceRow(ConnectionInterface $db, int $tenantId, string $sequenceName, int $nextValue): void
    {
        $db->table('tenant_sequences')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'sequence_name' => $sequenceName,
            'next_value' => $nextValue,
            'updated_at' => now(),
        ]);

        if ($db->table('tenant_sequences')
            ->where('tenant_id', $tenantId)
            ->where('sequence_name', $sequenceName)
            ->exists()) {
            return;
        }

        $db->table('tenant_sequences')->updateOrInsert(
            ['tenant_id' => $tenantId, 'sequence_name' => $sequenceName],
            ['updated_at' => now()],
        );
    }
}
