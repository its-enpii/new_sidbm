<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Backfill kolom `organization_profiles.id` (local id per tenant) yang kosong.
 *
 * Kolom `id` di shard adalah nomor urut lokal per tenant: NOT NULL, TANPA default,
 * TANPA auto_increment (`primary key` adalah `row_id`). Baris lama bisa punya
 * `id` NULL/0 (dari jalur migrasi legacy) sehingga insert berikutnya gagal
 * SQLSTATE 1364 atau bertabrakan dengan unique `(tenant_id, id)`.
 *
 * Migrasi ini hanya menyentuh baris yang `id`-nya NULL/0/punya default, memilih
 * angka terkecil yang masih bebas di tenant yang sama, lalu menaikkan
 * `tenant_sequences.organization_profiles` agar `next_value >= max(id) + 1`.
 * Idempoten: run kedua tidak mengubah apa pun.
 */
return new class extends Migration
{
    private const SEQUENCE = 'organization_profiles';

    public function up(): void
    {
        $connection = DB::connection((string) config('tenancy.tenant_connection', 'tenant'));
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasTable('organization_profiles') || ! $schema->hasColumn('organization_profiles', 'id')) {
            return;
        }

        // Kolom `id` harus selalu diisi eksplisit: default (bila ada) bukan nomor urut sah.
        $connection->transaction(function (ConnectionInterface $db): void {
            $tenants = $db->table('organization_profiles')
                ->select('tenant_id')
                ->distinct()
                ->orderBy('tenant_id')
                ->pluck('tenant_id');

            foreach ($tenants as $tenantId) {
                $tenantId = (int) $tenantId;
                $rows = $db->table('organization_profiles')
                    ->where('tenant_id', $tenantId)
                    ->whereRaw('(`id` IS NULL OR `id` = 0)')
                    ->orderBy('row_id')
                    ->get(['row_id', 'id']);

                if ($rows->isEmpty()) {
                    continue;
                }

                $taken = $db->table('organization_profiles')
                    ->where('tenant_id', $tenantId)
                    ->whereNotNull('id')
                    ->where('id', '>', 0)
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(static fn ($value): int => (int) $value)
                    ->values()
                    ->all();

                $takenCount = count($taken);
                $nextTakenIndex = 0;
                $candidate = 1;

                foreach ($rows as $row) {
                    // Lewati id yang sudah dipakai tenant ini: ambil angka terkecil yang bebas.
                    while ($nextTakenIndex < $takenCount && $taken[$nextTakenIndex] === $candidate) {
                        $nextTakenIndex++;
                        $candidate++;
                    }

                    // Kunci target tetap stabil walau `row_id` tidak unik/NULL di data legacy:
                    // tenant + nilai `id` lama + row_id (persis baris yang terbaca di atas).
                    $update = $db->table('organization_profiles')->where('tenant_id', $tenantId);
                    $row->id === null ? $update->whereNull('id') : $update->where('id', 0);

                    $rowId = $row->row_id;
                    $rowId === null
                        ? $update->whereNull('row_id')
                        : $update->where('row_id', $rowId);

                    $update->update(['id' => $candidate]);

                    $candidate++;
                }
            }

            $this->initializeSequences($db);
        });
    }

    public function down(): void
    {
        // Backfill data tidak dibalik: angka yang sudah diisi adalah identitas lokal sah.
    }

    /**
     * Jaga `tenant_sequences.organization_profiles.next_value >= max(id) + 1` per tenant,
     * supaya `TenantSequenceService::next()` tidak menghasilkan id yang sudah dipakai.
     */
    private function initializeSequences(ConnectionInterface $db): void
    {
        if (! $db->getSchemaBuilder()->hasTable('tenant_sequences')
            || ! $db->getSchemaBuilder()->hasColumn('tenant_sequences', 'sequence_name')) {
            return;
        }

        $maxima = $db->table('organization_profiles')
            ->selectRaw('tenant_id, MAX(id) as max_id')
            ->groupBy('tenant_id')
            ->get();

        if ($maxima->isEmpty()) {
            return;
        }

        foreach ($maxima as $row) {
            $tenantId = (int) $row->tenant_id;
            $nextValue = max(1, (int) $row->max_id + 1);

            $sequence = $db->table('tenant_sequences')
                ->where('tenant_id', $tenantId)
                ->where('sequence_name', self::SEQUENCE)
                ->first();

            if ($sequence === null) {
                // Tanpa baris tenant_registry, FK akan menolak insert; lewati saja.
                if ($db->getSchemaBuilder()->hasTable('tenant_registry')
                    && ! $db->table('tenant_registry')->where('id', $tenantId)->exists()) {
                    continue;
                }

                $db->table('tenant_sequences')->insert([
                    'tenant_id' => $tenantId,
                    'sequence_name' => self::SEQUENCE,
                    'next_value' => $nextValue,
                    'updated_at' => now(),
                ]);

                continue;
            }

            if ((int) $sequence->next_value < $nextValue) {
                $db->table('tenant_sequences')
                    ->where('tenant_id', $tenantId)
                    ->where('sequence_name', self::SEQUENCE)
                    ->update([
                        'next_value' => $nextValue,
                        'updated_at' => now(),
                    ]);
            }
        }
    }
};
