<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Migration\Support\LegacyConnection;
use App\Models\Platform\Tenant;
use App\Tenancy\Services\TenantSequenceService;
use App\Tenancy\Services\TenantWorkbench;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * TTD-6 / TTD-6b: import legacy ketua/sekretaris/bendahara from `kelompok_<lokasi>`
 * (siupk_sidbm) into groups + group_officers for the target tenant.
 *
 * Performance model (TTD-6b): the legacy DB lives behind a slow WAN link, so
 * work is done in a fixed, small number of queries regardless of officer count:
 *   - ONE tenant-wide members map (`members JOIN people`, normalized full_name),
 *     streamed in row_id chunks so the result set never gets huge;
 *   - ONE narrow SELECT per legacy kelompok table (id, nama_kelompok,
 *     kd_kelompok, desa, ketua, sekretaris, bendahara);
 *   - ONE preload each of organization_units, legacy_record_mappings, groups,
 *     active group_officers, group_members, then every name lookup is in memory;
 *   - inserts are batched into chunked multi-row INSERTs (CHUNK rows/query).
 *
 * Legacy officer columns hold a NAME (string), not a member id. The name is
 * normalized (trim, lowercase, collapse whitespace) after dropping a trailing
 * " / Wali"; exact match is tried first, then a first-token match. When the
 * name cannot be found, a minimal person + member is created (as before) so the
 * officer always points to a real member row. Rows created during the run are
 * registered in the in-memory maps, so one name never yields duplicates — and
 * re-runs find them through the preloaded map.
 *
 * Group match priority (strongest first):
 *   1. legacy_record_mappings (source 'group', source_id = legacy kelompok id),
 *      then groups.id === legacy kelompok id;
 *   2. groups.code === kd_kelompok bounded by organization_unit_row_id;
 *   3. normalized name (case-insensitive) bounded by organization_unit_row_id.
 *
 * Idempotent: an officer is only created when no active row exists for
 * (group_row_id, position); a differing name rotates the officer (end + insert).
 * tokens are left empty (NULL legacy) on purpose — SPK keeps them literal.
 */
final class ImportGroupOfficers extends Command
{
    /** legacy column => next group_officers.position */
    private const POSITIONS = [
        'ketua' => 'chair',
        'sekretaris' => 'secretary',
        'bendahara' => 'treasurer',
    ];

    /** rows per INSERT / UPDATE statement */
    private const CHUNK = 200;

    /** rows per SELECT when streaming members/people into the map */
    private const READ_CHUNK = 5000;

    /** prefix marker for member ids that are only queued (not yet inserted) */
    private const PENDING_MEMBER = 'pending-member:';

    /**
     * Tenant-wide in-memory indexes (built once per tenant by loadTenantMap()).
     *
     * @var array{
     *   members: array<string, array{member_row_id: int, group_row_id: int|null}>,
     *   by_person: array<string, int>,
     *   villages: array<int, array<string, int>>,
     *   village_tokens: array<int, array<string, int>>,
     *   people: array<string, int>
     * }|null
     */
    private ?array $tenantMap = null;

    private int $tenantMapId = 0;

    /** @var array<int, string> members.row_id => normalized full_name */
    private array $memberNames = [];

    /** @var array<int, string> people.row_id => normalized full_name (queued persons) */
    private array $personNames = [];

    /** @var array<string, string> normalized officer name => pending member ref (this run) */
    private array $queuedMemberRefByName = [];

    protected $signature = 'sidbm:import-group-officers
        {--tenant= : Tenant code or row ID}
        {--suffix= : Only import one legacy lokasi suffix (e.g. 13)}
        {--host= : Legacy DB host (default env LEGACY_DB_HOST)}
        {--port= : Legacy DB port (default env LEGACY_DB_PORT)}
        {--database= : Legacy DB name (default env LEGACY_DB_DATABASE)}
        {--user= : Legacy DB user (default env LEGACY_DB_USERNAME)}
        {--password= : Legacy DB password (default env LEGACY_DB_PASSWORD)}';

    protected $description = 'Import legacy ketua/sekretaris/bendahara (kelompok_*) into group_officers for a Next tenant.';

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
        $this->tenantMap = null;
        $this->memberNames = [];
        $this->personNames = [];
        $this->queuedMemberRefByName = [];

        try {
            return $workbench->run($tenant, function (Tenant $tenant) use ($legacy, $sequences): int {
                $tables = $this->discoverTables($legacy, (string) $this->option('suffix'));
                if ($tables === []) {
                    throw new RuntimeException("No legacy kelompok_<lokasi> table found (suffix filter: '".(string) $this->option('suffix')."').");
                }

                $connName = (string) config('tenancy.tenant_connection', 'tenant');
                $tenantId = (int) $tenant->row_id;

                // 1. Preload the members map ONCE per tenant.
                $this->loadTenantMap($connName, $tenantId);

                $run = [
                    'created' => 0, 'linked' => 0, 'updated' => 0, 'skipped' => 0,
                    'members_created' => 0, 'unmatched_groups' => 0,
                ];
                $warnings = [];

                DB::connection($connName)->transaction(function (ConnectionInterface $db) use (
                    $tables, $legacy, $tenantId, $sequences, &$run, &$warnings
                ): void {
                    $now = now()->format('Y-m-d H:i:s');

                    // 2. Preload Next-side lookup tables (fixed number of queries).
                    $lookup = $this->preloadLookup($db, $tenantId);

                    $total = count($tables);
                    foreach ($tables as $index => $table) {
                        $beforeCreated = $run['created'];
                        $beforeSkipped = $run['skipped'];

                        // 3. One narrow SELECT per legacy table.
                        $rows = $this->selectLegacyRows($legacy, $table);

                        // 4. Match in memory, queue rows, insert in batches.
                        $queue = [];
                        foreach ($rows as $row) {
                            $this->importRow(
                                $row, $table, $tenantId, $lookup, $queue, $sequences, $now, $run, $warnings,
                            );
                        }
                        $this->flushQueue($db, $tenantId, $lookup, $queue, $now);

                        // 6. Progress per legacy table (mandatory for monitoring).
                        echo sprintf(
                            "[%d/%d] %s: created=%d skipped=%d\n",
                            $index + 1,
                            $total,
                            $table,
                            $run['created'] - $beforeCreated,
                            $run['skipped'] - $beforeSkipped,
                        );
                    }
                });

                $this->info("Officers created: {$run['created']}");
                $this->info("Officers linked (existing member): {$run['linked']}");
                $this->info("Officers updated (rotated): {$run['updated']}");
                $this->info("Officers skipped: {$run['skipped']}");
                $this->info("People/members created: {$run['members_created']}");
                $this->info("Unmatched groups: {$run['unmatched_groups']}");

                foreach (array_slice($warnings, 0, 20) as $warning) {
                    $this->warn($warning);
                }
                if (count($warnings) > 20) {
                    $this->warn('... and '.(count($warnings) - 20).' more warnings.');
                }

                return self::SUCCESS;
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    // ------------------------------------------------------------------
    // Preload
    // ------------------------------------------------------------------

    /**
     * Preload the tenant-wide member/people maps with chunked queries.
     * Key = normalized full_name; the map is never fetched per officer.
     */
    private function loadTenantMap(string $connName, int $tenantId): void
    {
        if ($this->tenantMap !== null && $this->tenantMapId === $tenantId) {
            return;
        }

        $map = [
            'members' => [],
            'by_person' => [],
            'villages' => [],
            'village_tokens' => [],
            'people' => [],
        ];
        $this->memberNames = [];
        $this->personNames = [];

        // people: normalized full_name => person row_id (for person reuse).
        $after = 0;
        while (true) {
            $rows = DB::connection($connName)->table('people')
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->where('row_id', '>', $after)
                ->orderBy('row_id')
                ->limit(self::READ_CHUNK)
                ->get(['row_id', 'full_name']);
            if ($rows->isEmpty()) {
                break;
            }
            foreach ($rows as $p) {
                $after = (int) $p->row_id;
                $key = self::normalize((string) $p->full_name);
                if ($key !== '') {
                    $map['people'][$key] ??= (int) $p->row_id;
                    $this->personNames[(int) $p->row_id] = $key;
                }
            }
        }

        // members JOIN people: primary map + per-village indexes.
        $after = 0;
        while (true) {
            $rows = DB::connection($connName)->table('members as m')
                ->join('people as p', function ($j): void {
                    $j->on('p.tenant_id', '=', 'm.tenant_id')->on('p.row_id', '=', 'm.person_row_id');
                })
                ->where('m.tenant_id', $tenantId)
                ->whereNull('m.deleted_at')
                ->where('m.row_id', '>', $after)
                ->orderBy('m.row_id')
                ->limit(self::READ_CHUNK)
                ->get(['m.row_id as member_row_id', 'm.person_row_id', 'm.organization_unit_row_id', 'p.full_name']);
            if ($rows->isEmpty()) {
                break;
            }
            foreach ($rows as $r) {
                $after = (int) $r->member_row_id;
                $key = self::normalize((string) $r->full_name);
                if ($key === '') {
                    continue;
                }
                $this->memberNames[(int) $r->member_row_id] = $key;
                $map['by_person'][$key] ??= (int) $r->member_row_id;
                if (! isset($map['members'][$key])) {
                    $map['members'][$key] = ['member_row_id' => (int) $r->member_row_id, 'group_row_id' => null];
                }
                if ($r->organization_unit_row_id !== null) {
                    $unit = (int) $r->organization_unit_row_id;
                    $map['villages'][$unit][$key] ??= (int) $r->member_row_id;
                    $token = self::firstToken($key);
                    if ($token !== '') {
                        $map['village_tokens'][$unit][$token] ??= (int) $r->member_row_id;
                    }
                }
            }
        }

        $this->tenantMap = $map;
        $this->tenantMapId = $tenantId;
    }

    /**
     * Next-side lookup tables, loaded once per run (one query each).
     *
     * @return array{
     *   units_by_name: array<string, int>,
     *   mappings: array<string, int>,
     *   groups: array<int, object>,
     *   groups_by_legacy_id: array<int, object>,
     *   groups_by_unit: array<int, list<object>>,
     *   active_officers: array<string, array{row_id: int, member_row_id: int}>,
     *   group_members: array<string, true>,
     *   group_member_names: array<int, array<string, int>>
     * }
     */
    private function preloadLookup(ConnectionInterface $db, int $tenantId): array
    {
        $unitsByName = [];
        foreach ($db->table('organization_units')->where('tenant_id', $tenantId)->get(['row_id', 'code', 'name']) as $u) {
            $key = self::normalize((string) $u->name);
            if ($key !== '' && ! isset($unitsByName[$key])) {
                $unitsByName[$key] = (int) $u->row_id;
            }
            $compact = preg_replace('/\D+/', '', (string) $u->code) ?? '';
            if ($compact !== '' && ! isset($unitsByName[$compact])) {
                $unitsByName[$compact] = (int) $u->row_id;
            }
        }

        $mappings = [];
        foreach ($db->table('legacy_record_mappings')
            ->where('tenant_id', $tenantId)
            ->where('source_secondary_key', 'group')
            ->where('target_table', 'groups')
            ->orderBy('row_id')
            ->get(['source_id', 'target_row_id']) as $m) {
            $mappings[(string) $m->source_id] ??= (int) $m->target_row_id;
        }

        $groups = [];
        $groupsByLegacyId = [];
        $groupsByUnit = [];
        foreach ($db->table('groups')
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->orderBy('row_id')
            ->get(['row_id', 'id', 'code', 'name', 'organization_unit_row_id', 'established_at']) as $g) {
            $group = (object) [
                'row_id' => (int) $g->row_id,
                'legacy_id' => (int) $g->id,
                'code' => (string) ($g->code ?? ''),
                'name_key' => self::normalize((string) ($g->name ?? '')),
                'organization_unit_row_id' => $g->organization_unit_row_id !== null ? (int) $g->organization_unit_row_id : null,
                'established_at' => $g->established_at,
            ];
            $groups[(int) $g->row_id] = $group;
            $groupsByLegacyId[(int) $g->id] ??= $group;
            if ($group->organization_unit_row_id !== null) {
                $groupsByUnit[$group->organization_unit_row_id][] = $group;
            }
        }

        $activeOfficers = [];
        foreach ($db->table('group_officers')
            ->where('tenant_id', $tenantId)
            ->whereNull('ended_at')
            ->orderBy('row_id')
            ->get(['row_id', 'group_row_id', 'position', 'member_row_id']) as $o) {
            $activeOfficers[(int) $o->group_row_id.'|'.(string) $o->position] ??= [
                'row_id' => (int) $o->row_id,
                'member_row_id' => (int) $o->member_row_id,
            ];
        }

        $groupMembers = [];
        foreach ($db->table('group_members')
            ->where('tenant_id', $tenantId)
            ->get(['group_row_id', 'member_row_id']) as $gm) {
            $groupMembers[(int) $gm->group_row_id.'|'.(int) $gm->member_row_id] = true;
        }

        // Names of the members attached to each group, so the "member already in
        // this group" match happens in memory too.
        $groupMemberNames = [];
        foreach ($groupMembers as $key => $_) {
            [$gid, $mid] = array_map('intval', explode('|', (string) $key));
            $name = $this->memberNames[$mid] ?? null;
            if ($name !== null && $name !== '') {
                $groupMemberNames[$gid][$name] ??= $mid;
            }
        }

        return [
            'units_by_name' => $unitsByName,
            'mappings' => $mappings,
            'groups' => $groups,
            'groups_by_legacy_id' => $groupsByLegacyId,
            'groups_by_unit' => $groupsByUnit,
            'active_officers' => $activeOfficers,
            'group_members' => $groupMembers,
            'group_member_names' => $groupMemberNames,
        ];
    }

    // ------------------------------------------------------------------
    // Legacy read + in-memory matching
    // ------------------------------------------------------------------

    /**
     * One narrow SELECT per legacy kelompok table (no `SELECT *`, no per-row I/O).
     *
     * @return list<object>
     */
    private function selectLegacyRows(LegacyConnection $legacy, string $table): array
    {
        $legacy->assertSafeTableName($table);

        $columns = array_map(
            static fn (object $c): string => strtolower((string) $c->COLUMN_NAME),
            $legacy->columns($table),
        );
        if (! in_array('id', $columns, true)) {
            return [];
        }

        $select = [];
        foreach (['id', 'nama_kelompok', 'nama', 'kd_kelompok', 'desa', 'ketua', 'sekretaris', 'bendahara'] as $column) {
            if (in_array($column, $columns, true)) {
                $select[] = "`{$column}`";
            }
        }

        $sql = 'SELECT '.implode(', ', $select)." FROM `{$table}`";
        if (in_array('deleted_at', $columns, true)) {
            $sql .= ' WHERE deleted_at IS NULL';
        }

        return $legacy->select($sql);
    }

    /**
     * Resolve one legacy kelompok row in memory and queue rows to insert.
     * Nothing is written here; see flushQueue().
     *
     * @param  array<string, mixed>  $lookup
     * @param  array<string, mixed>  $queue
     * @param  array<string, int>  $run
     * @param  list<string>  $warnings
     */
    private function importRow(
        object $row,
        string $table,
        int $tenantId,
        array &$lookup,
        array &$queue,
        TenantSequenceService $sequences,
        string $now,
        array &$run,
        array &$warnings,
    ): void {
        $legacyId = (int) ($row->id ?? 0);
        $name = trim((string) ($row->nama_kelompok ?? $row->nama ?? ''));
        if ($legacyId <= 0 || $name === '') {
            $run['skipped']++;

            return;
        }

        $unitRowId = $this->resolveUnit((string) ($row->desa ?? ''), $lookup['units_by_name']);
        $group = $this->resolveGroup($lookup, $legacyId, $row, $name, $unitRowId);
        if ($group === null) {
            $run['unmatched_groups']++;
            $warnings[] = "{$table}#{$legacyId} ({$name}): no matching group";

            return;
        }

        $groupRowId = (int) $group->row_id;
        $groupUnitId = $group->organization_unit_row_id ?? $unitRowId;
        $queue['tenant_id'] = $tenantId;

        foreach (self::POSITIONS as $column => $position) {
            $raw = trim((string) ($row->{$column} ?? ''));
            if ($raw === '' || $raw === '0' || $raw === '-') {
                $run['skipped']++;

                continue;
            }

            // "Nama / Wali" → the member name is the part before " / ".
            $normalized = self::normalizeOfficerName($raw);
            if ($normalized === '') {
                $run['skipped']++;

                continue;
            }

            [$memberRef, $linked] = $this->resolveMember($normalized, $raw, $groupRowId, $groupUnitId, $lookup, $queue, $sequences, $now, $run);
            if ($linked) {
                $run['linked']++;
            }

            // Idempotency: an active (group, position) officer is never duplicated.
            // Pending members (queued in this run) use the normalized name as the
            // stable comparison value.
            $key = $groupRowId.'|'.$position;
            $compare = is_int($memberRef) ? $memberRef : 'name:'.$normalized;
            $active = $lookup['active_officers'][$key] ?? null;
            if ($active !== null) {
                if ($active['member_row_id'] === $compare) {
                    $run['skipped']++;

                    continue;
                }

                $queue['updates'][$active['row_id']] = true;
                $run['updated']++;
            }
            $lookup['active_officers'][$key] = ['row_id' => 0, 'member_row_id' => $compare];

            $queue['officers'][] = [
                'tenant_id' => $tenantId,
                'id' => $sequences->next('group_officers'),
                'group_row_id' => $groupRowId,
                'member_row_id' => $memberRef,
                'position' => $position,
                'started_at' => $group->established_at ?? substr($now, 0, 10),
                'ended_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $run['created']++;

            $this->queueGroupLink($lookup, $queue, $tenantId, $groupRowId, $memberRef, $sequences, $now);
        }
    }

    /**
     * Match an officer name to a member. Order (same as the per-row version):
     * (a) a member already attached to this group, (b) any member of the
     * group's village, (c) any member with that name, (d) an existing person
     * (→ new member in this village), (e) a new minimal person + member.
     * Exact normalized match first; otherwise a first-token match.
     *
     * @param  array<string, mixed>  $lookup
     * @param  array<string, mixed>  $queue
     * @param  array<string, int>  $run
     * @return array{0: int|string, 1: bool} [member reference, linked-to-existing]
     */
    private function resolveMember(
        string $normalized,
        string $raw,
        int $groupRowId,
        ?int $unitRowId,
        array &$lookup,
        array &$queue,
        TenantSequenceService $sequences,
        string $now,
        array &$run,
    ): array {
        $map = $this->tenantMap ?? ['members' => [], 'by_person' => [], 'villages' => [], 'village_tokens' => [], 'people' => []];
        $token = self::firstToken($normalized);

        // (a) member already attached to this group.
        $hit = $lookup['group_member_names'][$groupRowId][$normalized] ?? null;
        if ($hit !== null) {
            return [$hit, true];
        }
        if ($token !== '') {
            foreach ($lookup['group_member_names'][$groupRowId] ?? [] as $name => $mid) {
                if (self::firstToken((string) $name) === $token) {
                    return [$mid, true];
                }
            }
        }

        // (b) member of the same village.
        if ($unitRowId !== null) {
            $hit = $map['villages'][$unitRowId][$normalized] ?? null;
            if ($hit === null && $token !== '') {
                $hit = $map['village_tokens'][$unitRowId][$token] ?? null;
            }
            if ($hit !== null) {
                return [$hit, true];
            }
        }

        // (c) any member with the same name (tenant wide).
        $hit = $map['members'][$normalized]['member_row_id'] ?? null;
        if ($hit !== null) {
            return [$hit, true];
        }
        if ($token !== '') {
            foreach ($map['members'] as $name => $entry) {
                if (self::firstToken((string) $name) === $token) {
                    return [$entry['member_row_id'], true];
                }
            }
        }

        // A member for this name was already queued earlier in this run.
        if (isset($this->queuedMemberRefByName[$normalized])) {
            return [$this->queuedMemberRefByName[$normalized], false];
        }

        // (d) an existing person (member of another village): new member only.
        $personRowId = $map['people'][$normalized] ?? null;
        if ($personRowId !== null) {
            $ref = $this->queueNewMember($unitRowId, $raw, $personRowId, null, $queue, $sequences, $now);
            $this->queuedMemberRefByName[$normalized] = $ref;
            $run['members_created']++;

            return [$ref, false];
        }

        // (e) brand new minimal person + member.
        $personId = $sequences->next('people');
        $ref = $this->queueNewMember($unitRowId, $raw, null, $personId, $queue, $sequences, $now);
        $this->queuedMemberRefByName[$normalized] = $ref;
        $map['people'][$normalized] = -$personId; // negative marker: queued person
        $this->personNames[-$personId] = $normalized;
        $run['members_created']++;

        return [$ref, false];
    }

    /**
     * Queue a minimal person (when $personRowId is null) + member row.
     *
     * @param  array<string, mixed>  $queue
     * @return string pending member reference
     */
    private function queueNewMember(
        ?int $unitRowId,
        string $raw,
        ?int $personRowId,
        ?int $personLocalId,
        array &$queue,
        TenantSequenceService $sequences,
        string $now,
    ): string {
        if ($personLocalId !== null) {
            $queue['people'][] = [
                'tenant_id' => $queue['tenant_id'],
                'id' => $personLocalId,
                'public_id' => (string) Str::ulid(),
                'national_identity_number' => null,
                'family_card_number' => null,
                'full_name' => trim(explode(' / ', $raw, 2)[0]),
                'gender' => null,
                'birth_place' => null,
                'birth_date' => null,
                'phone' => null,
                'photo_path' => null,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ];
        }

        $memberId = $sequences->next('members');
        $queue['members'][] = [
            'tenant_id' => $queue['tenant_id'],
            'id' => $memberId,
            'public_id' => (string) Str::ulid(),
            'person_row_id' => $personRowId,
            'person_local_id' => $personLocalId,
            'organization_unit_row_id' => $unitRowId,
            'member_number' => 'OFF-'.$memberId,
            'registered_at' => substr($now, 0, 10),
            'status' => 'active',
            'registered_by_user_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ];

        return self::PENDING_MEMBER.$memberId;
    }

    /**
     * Queue a group_members row (deduped by group+member, existing rows included).
     *
     * @param  array<string, mixed>  $lookup
     * @param  array<string, mixed>  $queue
     */
    private function queueGroupLink(
        array &$lookup,
        array &$queue,
        int $tenantId,
        int $groupRowId,
        int|string $memberRef,
        TenantSequenceService $sequences,
        string $now,
    ): void {
        $key = $groupRowId.'|'.$memberRef;
        if (isset($lookup['group_members'][$key]) || isset($queue['group_link_keys'][$key])) {
            return;
        }
        $queue['group_link_keys'][$key] = true;
        $queue['group_members'][] = [
            'tenant_id' => $tenantId,
            'id' => $sequences->next('group_members'),
            'group_row_id' => $groupRowId,
            'member_row_id' => $memberRef,
            'joined_at' => substr($now, 0, 10),
            'left_at' => null,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    // ------------------------------------------------------------------
    // Batched writes
    // ------------------------------------------------------------------

    /**
     * Write one legacy table's queued rows in batched INSERT/UPDATEs.
     *
     * Order matters for FK resolution: people → members (person_local_id is
     * bound to the real row_id; pending member refs are rewritten to row_ids) →
     * group_members → group_officers → rotation UPDATEs.
     *
     * @param  array<string, mixed>  $lookup
     * @param  array<string, mixed>  $queue
     */
    private function flushQueue(
        ConnectionInterface $db,
        int $tenantId,
        array &$lookup,
        array &$queue,
        string $now,
    ): void {
        if (($queue['officers'] ?? []) === [] && ($queue['group_members'] ?? []) === [] && ($queue['members'] ?? []) === []) {
            return;
        }

        // 1. New minimal persons.
        $personRowByLocalId = [];
        if (($queue['people'] ?? []) !== []) {
            $this->insertChunks($db, 'people', $queue['people']);
            $localIds = array_map(static fn (array $p): int => (int) $p['id'], $queue['people']);
            foreach ($db->table('people')->where('tenant_id', $tenantId)->whereIn('id', $localIds)->get(['row_id', 'id']) as $p) {
                $personRowByLocalId[(int) $p->id] = (int) $p->row_id;
            }
            // Rewrite the "queued person" markers in the tenant map.
            foreach ($queue['people'] as $p) {
                $localId = (int) $p['id'];
                $rowId = $personRowByLocalId[$localId] ?? null;
                $key = $this->personNames[-$localId] ?? null;
                if ($rowId === null || $key === null) {
                    continue;
                }
                $this->tenantMap['people'][$key] = $rowId;
                $this->personNames[$rowId] = $key;
                unset($this->personNames[-$localId]);
            }
        }

        // 2. Members; pending refs (person + member row_id) are resolved here.
        $memberRowByLocalId = [];
        if (($queue['members'] ?? []) !== []) {
            $rows = [];
            foreach ($queue['members'] as $m) {
                if ($m['person_row_id'] === null && $m['person_local_id'] !== null) {
                    $m['person_row_id'] = $personRowByLocalId[(int) $m['person_local_id']] ?? null;
                }
                if ($m['person_row_id'] === null) {
                    continue; // person insert failed; skip the orphan member
                }
                unset($m['person_local_id']);
                $rows[] = $m;
            }
            $this->insertChunks($db, 'members', $rows);

            $memberIds = array_map(static fn (array $m): int => (int) $m['id'], $rows);
            if ($memberIds !== []) {
                foreach ($db->table('members')->where('tenant_id', $tenantId)->whereIn('id', $memberIds)
                    ->get(['row_id', 'id', 'person_row_id', 'organization_unit_row_id']) as $m) {
                    $memberRowByLocalId[(int) $m->id] = (int) $m->row_id;
                    $name = $this->personNames[(int) $m->person_row_id] ?? null;
                    if ($name === null || $name === '') {
                        continue;
                    }
                    // Register created members so the same name is reused this run.
                    $this->memberNames[(int) $m->row_id] = $name;
                    $this->tenantMap['members'][$name] ??= ['member_row_id' => (int) $m->row_id, 'group_row_id' => null];
                    $this->tenantMap['by_person'][$name] ??= (int) $m->row_id;
                    if ($m->organization_unit_row_id !== null) {
                        $unit = (int) $m->organization_unit_row_id;
                        $this->tenantMap['villages'][$unit][$name] ??= (int) $m->row_id;
                        $token = self::firstToken($name);
                        if ($token !== '') {
                            $this->tenantMap['village_tokens'][$unit][$token] ??= (int) $m->row_id;
                        }
                    }
                }
            }
        }

        // Rewrite pending member references to real member row_ids.
        $rewriteRef = static function (int|string $ref) use ($memberRowByLocalId): int {
            if (is_string($ref) && str_starts_with($ref, self::PENDING_MEMBER)) {
                $localId = (int) substr($ref, strlen(self::PENDING_MEMBER));

                return $memberRowByLocalId[$localId] ?? $localId;
            }

            return (int) $ref;
        };

        // 3. group_members (attach pending members).
        if (($queue['group_members'] ?? []) !== []) {
            $rows = [];
            foreach ($queue['group_members'] as $gm) {
                $gm['member_row_id'] = $rewriteRef($gm['member_row_id']);
                $rows[] = $gm;
                // Remember the real link so later tables skip a duplicate row.
                $lookup['group_members'][(int) $gm['group_row_id'].'|'.(int) $gm['member_row_id']] = true;
                $name = $this->memberNames[(int) $gm['member_row_id']] ?? null;
                if ($name !== null) {
                    $lookup['group_member_names'][(int) $gm['group_row_id']][$name] ??= (int) $gm['member_row_id'];
                }
            }
            $this->insertChunks($db, 'group_members', $rows);
        }

        // 4. group_officers (attach pending members).
        if (($queue['officers'] ?? []) !== []) {
            $rows = [];
            foreach ($queue['officers'] as $o) {
                $o['member_row_id'] = $rewriteRef($o['member_row_id']);
                $rows[] = $o;
            }
            $this->insertChunks($db, 'group_officers', $rows);
        }

        // 5. End the active officers replaced by a rotation (chunked UPDATE).
        if (($queue['updates'] ?? []) !== []) {
            foreach (array_chunk(array_keys($queue['updates']), self::CHUNK) as $chunk) {
                $db->table('group_officers')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('row_id', $chunk)
                    ->update(['ended_at' => substr($now, 0, 10), 'updated_at' => $now]);
            }
        }
    }

    /**
     * Multi-row INSERT, at most CHUNK rows per statement.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function insertChunks(ConnectionInterface $db, string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            if ($chunk !== []) {
                $db->table($table)->insert($chunk);
            }
        }
    }

    // ------------------------------------------------------------------
    // Group / unit resolution (in memory)
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $lookup
     */
    private function resolveGroup(array &$lookup, int $legacyId, object $row, string $name, ?int $unitRowId): ?object
    {
        // 1. legacy mapping (strongest), then groups.id === legacy kelompok id.
        $mappedRowId = $lookup['mappings'][(string) $legacyId] ?? null;
        if ($mappedRowId !== null && isset($lookup['groups'][$mappedRowId])) {
            return $lookup['groups'][$mappedRowId];
        }
        if (isset($lookup['groups_by_legacy_id'][$legacyId])) {
            return $lookup['groups_by_legacy_id'][$legacyId];
        }

        $candidates = $unitRowId !== null
            ? ($lookup['groups_by_unit'][$unitRowId] ?? [])
            : array_values($lookup['groups']);

        // 2. legacy kd_kelompok → groups.code, bounded by village.
        $code = trim((string) ($row->kd_kelompok ?? ''));
        if ($code !== '') {
            foreach ($candidates as $candidate) {
                if ($candidate->code === $code) {
                    return $candidate;
                }
            }
        }

        // 3. normalized name (case-insensitive), bounded by village.
        $needle = self::normalize($name);
        foreach ($candidates as $candidate) {
            if ($candidate->name_key === $needle) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<string, int>  $unitsByName
     */
    private function resolveUnit(string $raw, array $unitsByName): ?int
    {
        $key = self::normalize($raw);
        if ($key === '') {
            return null;
        }
        if (isset($unitsByName[$key])) {
            return $unitsByName[$key];
        }
        $compact = preg_replace('/\D+/', '', $raw) ?? '';
        if ($compact !== '' && isset($unitsByName[$compact])) {
            return $unitsByName[$compact];
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Legacy table discovery / config / helpers
    // ------------------------------------------------------------------

    /**
     * @return list<string>
     */
    private function discoverTables(LegacyConnection $legacy, string $suffix): array
    {
        if ($legacy->connection()->getDriverName() === 'sqlite') {
            $rows = $legacy->select(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'kelompok\\_%' ESCAPE '\\' ORDER BY name"
            );
        } else {
            $rows = $legacy->select('SHOW TABLES LIKE "kelompok\\_%"');
        }

        $tables = [];
        foreach ($rows as $row) {
            $name = (string) (array_values((array) $row)[0] ?? '');
            if (preg_match('/^kelompok_(\d+)$/', $name) !== 1) {
                continue;
            }
            if ($suffix !== '' && substr($name, strlen('kelompok_')) !== $suffix) {
                continue;
            }
            $tables[] = $name;
        }

        return $tables;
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
        return strtolower(trim(preg_replace('/\s+/', ' ', $value) ?? $value));
    }

    /** "Nama / Wali" → normalize("Nama"). */
    private static function normalizeOfficerName(string $value): string
    {
        return self::normalize(explode(' / ', $value, 2)[0]);
    }

    private static function firstToken(string $value): string
    {
        $parts = preg_split('/\s+/', trim($value)) ?: [];
        $first = $parts[0] ?? '';

        return $first === '' ? '' : (ctype_digit($first) ? '' : $first);
    }
}
