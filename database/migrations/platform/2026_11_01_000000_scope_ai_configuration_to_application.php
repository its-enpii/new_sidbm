<?php

declare(strict_types=1);

use Enpii\Assistant\Models\Persona;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SIDBM has exactly ONE AI configuration for the whole application.
 *
 * Configuration data (persona/system prompt/tool selection) is scoped by
 * application_id; usage data (conversations/messages/tool executions) stays
 * scoped by tenant_id. The ai_* tables live ONLY on the assistant runtime
 * connection (`rag`, the Persona model connection) — never on the default or
 * platform connections. Package core migrations must precede this one; if the
 * tables are missing on `rag` the migration fails loudly instead of being
 * recorded as applied while the runtime store stays unscoped.
 *
 * Safe on MySQL and SQLite: no "ADD COLUMN + UNIQUE" in one statement, foreign
 * keys untouched, redundant personas are removed only after every reference
 * and pivot link has been remapped onto the canonical persona.
 */
return new class extends Migration
{
    private const APPLICATION_ID = 'sidbm';

    /**
     * Tables carrying a legacy persona reference (nullable, nullOnDelete FK).
     */
    private const PERSONA_REFERENCE_TABLES = [
        'ai_conversations',
        'ai_knowledge_sources',
    ];

    public function up(): void
    {
        $connection = $this->ragConnection();

        // Platform-only test environments (platform SQLite rebuild) never ran
        // the package migrations on RAG; skip there instead of failing an
        // unrelated rebuild. Production always migrates RAG first.
        if (! Schema::connection($connection)->hasTable('ai_personas')
            && $this->runningInTestEnvironment()) {
            return;
        }

        if (! Schema::connection($connection)->hasTable('ai_personas')
            || ! Schema::connection($connection)->hasTable('ai_tools')) {
            throw new RuntimeException(
                "AI configuration migration requires ai_personas and ai_tools on the 'rag' "
                .'connection, which is where the enpii/assistant models run. Run the package '
                .'core migrations first: php artisan migrate --database=rag '
                .'--path=vendor/enpii/assistant/database/migrations'
            );
        }

        $this->applyOnConnection($connection);
    }

    private function runningInTestEnvironment(): bool
    {
        return app()->runningUnitTests();
    }

    /**
     * The package runtime connection (Persona model / TargetsRagConnection) —
     * never the default or platform aliases, which hold unrelated data.
     */
    private function ragConnection(): string
    {
        try {
            $name = (new Persona)->getConnectionName();
            if (is_string($name) && $name !== '') {
                return $name;
            }
        } catch (Throwable) {
            // Fall through to the configured assistant connection below.
        }

        $configured = (string) config('database.connections.rag.driver', '');
        if ($configured !== '') {
            return 'rag';
        }

        throw new RuntimeException(
            "No runtime AI database connection is configured. Define 'database.connections.rag' "
            .'so the enpii/assistant models and this migration target the same store.'
        );
    }

    private function applyOnConnection(string $connection): void
    {
        // Legacy databases (shared RAG store) carry application_id as a bigint
        // FK to applications.id while this application resolves personas by
        // its slug. Normalise to the slug-string form BEFORE backfilling.
        $this->convertLegacyIntegerApplicationIds($connection);

        $this->addApplicationColumn($connection, 'ai_personas');
        $this->addApplicationColumn($connection, 'ai_tools');

        // SQLite emulates ADD COLUMN via a table rebuild: reopen the connection
        // afterwards so no stale handle keeps reading the superseded file.
        DB::purge($connection);

        if (! Schema::connection($connection)->hasColumn('ai_personas', 'application_id')
            || ! Schema::connection($connection)->hasColumn('ai_tools', 'application_id')) {
            throw new RuntimeException("Failed to add application_id on '{$connection}'.");
        }

        // Backfill authored rows in place; never read a column-less row first
        // (queued results keep stale handles after a schema rebuild).
        DB::connection($connection)->table('ai_personas')
            ->whereNull('application_id')
            ->update(['application_id' => self::APPLICATION_ID]);

        DB::connection($connection)->table('ai_tools')
            ->whereNull('application_id')
            ->update(['application_id' => self::APPLICATION_ID]);

        $this->consolidatePersonas($connection);
        $this->dedupeToolsPerApplication($connection);

        // Tool names are unique per application once tools are application-scoped.
        if ($this->hasIndex($connection, 'ai_tools', 'ai_tools_name_unique')) {
            Schema::connection($connection)->table('ai_tools', function (Blueprint $table): void {
                $table->dropUnique('ai_tools_name_unique');
            });
        }

        $this->addApplicationIdIndex($connection, 'ai_personas');
        $this->addApplicationIdIndex($connection, 'ai_tools');
    }

    public function down(): void
    {
        $this->revertOnConnection($this->ragConnection());
    }

    private function revertOnConnection(string $connection): void
    {
        if (! Schema::connection($connection)->hasTable('ai_personas')) {
            return;
        }

        // Plain `*_application_id_index` WAJIB ikut dibuang: SQLite merebuild
        // tabel saat DROP COLUMN dan menolak selama masih ada indeks yang
        // mereferensikan kolom itu ("error in index ... no such column").
        foreach (['ai_tools_application_name_unique', 'ai_tools_name_unique'] as $index) {
            $this->dropIndexIfExists($connection, 'ai_tools', $index);
        }

        $this->dropIndexIfExists($connection, 'ai_tools', 'ai_tools_application_id_index');
        $this->dropIndexIfExists($connection, 'ai_personas', 'ai_personas_application_id_unique');
        $this->dropIndexIfExists($connection, 'ai_personas', 'ai_personas_application_id_index');

        // SQLite emulates DROP COLUMN by rebuilding the table; reopen the
        // connection afterwards so no handle keeps pointing at the old file.
        if (Schema::connection($connection)->hasColumn('ai_tools', 'application_id')) {
            Schema::connection($connection)->table('ai_tools', function (Blueprint $table): void {
                $table->dropColumn('application_id');
            });
            DB::purge($connection);
        }

        if (Schema::connection($connection)->hasColumn('ai_personas', 'application_id')) {
            Schema::connection($connection)->table('ai_personas', function (Blueprint $table): void {
                $table->dropColumn('application_id');
            });
            DB::purge($connection);
        }

        if (! $this->hasIndex($connection, 'ai_tools', 'ai_tools_name_unique')) {
            Schema::connection($connection)->table('ai_tools', function (Blueprint $table): void {
                $table->unique('name', 'ai_tools_name_unique');
            });
        }
    }

    /**
     * Convert a legacy bigint application_id column to string(64) with slug
     * values, in place (ALTER ... USING on PostgreSQL, dbal-free change()
     * elsewhere). Integer → slug mapping comes strictly from the platform
     * `applications` table; when that table is unavailable every row is
     * assigned to THIS application (the RAG store now belongs to one app).
     */
    private function convertLegacyIntegerApplicationIds(string $connection): void
    {
        foreach (['ai_personas', 'ai_tools'] as $table) {
            if (! Schema::connection($connection)->hasColumn($table, 'application_id')) {
                continue;
            }

            $type = strtolower((string) Schema::connection($connection)->getColumnType($table, 'application_id'));
            if (str_contains($type, 'char') || str_contains($type, 'text') || str_contains($type, 'enum')) {
                // Already the slug-string form: run the existing flow unchanged.
                continue;
            }

            $legacyIds = DB::connection($connection)->table($table)
                ->select('application_id')
                ->distinct()
                ->pluck('application_id')
                ->filter(static fn ($id): bool => $id !== null)
                ->map(static fn ($id): string => (string) $id)
                ->values()
                ->all();

            $map = $this->legacyApplicationIdMap($legacyIds);

            // Free the column from its keys before the type change.
            foreach ($this->applicationIdIndexNames($connection, $table) as $index) {
                $this->dropIndexIfExists($connection, $table, $index);
            }

            $this->castApplicationIdToStringColumn($connection, $table);

            // Old values and slugs never collide (numeric vs alphabetic), so
            // remap after the cast while the original values are still readable.
            foreach ($map as $legacyId => $slug) {
                DB::connection($connection)->table($table)
                    ->where('application_id', $legacyId)
                    ->update(['application_id' => $slug]);
            }

            // Anything unmapped belongs to THIS sole application.
            $db = DB::connection($connection);
            $unmapped = $db->table($table)->whereNull('application_id')
                ->orWhereIn('application_id', $legacyIds);
            foreach (array_values($map) as $slug) {
                $unmapped->where('application_id', '!=', $slug);
            }
            $unmapped->update(['application_id' => self::APPLICATION_ID]);
        }
    }

    /**
     * @param  array<int, string>  $legacyIds
     * @return array<string, string>
     */
    private function legacyApplicationIdMap(array $legacyIds): array
    {
        if ($legacyIds === []) {
            return [];
        }

        try {
            if (! Schema::connection('platform')->hasTable('applications')) {
                return [];
            }

            $numericIds = array_values(array_filter($legacyIds, 'ctype_digit'));
            $rows = DB::connection('platform')->table('applications')->get(['id', 'slug']);

            $mapped = [];
            foreach ($rows as $row) {
                $id = (string) $row->id;
                if (in_array($id, $numericIds, true)) {
                    $mapped[$id] = (string) $row->slug;
                }
            }

            return $mapped;
        } catch (Throwable) {
            return [];
        }
    }

    private function castApplicationIdToStringColumn(string $connection, string $table): void
    {
        if ($this->isPostgres($connection)) {
            $wrapped = (string) DB::connection($connection)->getQueryGrammar()->wrapTable($table);
            DB::connection($connection)->statement(
                "ALTER TABLE {$wrapped} ALTER COLUMN application_id TYPE VARCHAR(64) USING application_id::varchar(64)"
            );
            DB::connection($connection)->statement(
                "ALTER TABLE {$wrapped} ALTER COLUMN application_id DROP NOT NULL"
            );
            DB::purge($connection);

            return;
        }

        if ($this->isSqlite($connection)) {
            $this->rebuildSqliteColumn($connection, $table);

            return;
        }

        try {
            Schema::connection($connection)->table($table, function (Blueprint $blueprint): void {
                $blueprint->string('application_id', 64)->nullable()->change();
            });
        } catch (Throwable) {
            // dbal-free drivers that cannot change a column type: drop + re-add.
            Schema::connection($connection)->table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('application_id');
            });
            Schema::connection($connection)->table($table, function (Blueprint $blueprint): void {
                $blueprint->string('application_id', 64)->nullable();
            });
        }

        DB::purge($connection);
    }

    /**
     * SQLite has no ALTER COLUMN TYPE: rebuild the table (its schema entry,
     * indexes and foreign keys) keeping the stored application_id values, then
     * declare that column as VARCHAR(64) NULL.
     */
    private function rebuildSqliteColumn(string $connection, string $table): void
    {
        $db = DB::connection($connection);
        $createSql = (string) $db->selectOne(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$table]
        )->sql;

        $rows = $db->table($table)->get();
        $createSql = (string) preg_replace(
            '/"?application_id"?\s+(INTEGER|BIGINT|INT|SMALLINT|NUMERIC|DECIMAL|REAL|DOUBLE|FLOAT|VARCHAR(?:\(\d+\))?|TEXT)(?:\s+NOT\s+NULL)?[^,)]*/i',
            'application_id VARCHAR(64) NULL',
            $createSql,
            1
        );

        $indexes = [];
        foreach ($db->select("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL", [$table]) as $index) {
            $indexes[] = (string) $index->sql;
        }

        $legacyId = '_legacy_'.$table;

        Schema::connection($connection)->disableForeignKeyConstraints();
        try {
            $db->statement("DROP TABLE IF EXISTS \"{$legacyId}\"");
            $db->statement("CREATE TABLE \"{$legacyId}\" AS SELECT * FROM \"{$table}\"");
            $db->statement("DROP TABLE \"{$table}\"");
            $db->statement($createSql);

            foreach ($rows as $row) {
                $values = (array) $row;
                $values['application_id'] = $row->application_id === null
                    ? null
                    : (string) $row->application_id;
                $db->table($table)->insert($values);
            }

            foreach ($indexes as $indexSql) {
                $db->statement($indexSql);
            }
        } finally {
            $db->statement("DROP TABLE IF EXISTS \"{$legacyId}\"");
            Schema::connection($connection)->enableForeignKeyConstraints();
        }

        DB::purge($connection);
    }

    private function isSqlite(string $connection): bool
    {
        try {
            return Schema::connection($connection)->getConnection()->getDriverName() === 'sqlite';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<int, string>
     */
    private function applicationIdIndexNames(string $connection, string $table): array
    {
        $names = [];

        try {
            $schema = Schema::connection($connection);
            if (method_exists($schema, 'getIndexes')) {
                foreach ($schema->getIndexes($table) as $index) {
                    $columns = array_map('strtolower', array_map('strval', (array) ($index['columns'] ?? [])));
                    if (in_array('application_id', $columns, true)) {
                        $names[] = (string) $index['name'];
                    }
                }
            }
        } catch (Throwable) {
            // Fall back to the known generated names below.
        }

        if ($names === []) {
            $names = [
                $table.'_application_id_slug_unique',
                $table.'_application_id_name_unique',
                $table.'_application_id_unique',
                $table.'_application_id_index',
            ];
        }

        return array_values(array_unique($names));
    }

    private function isPostgres(string $connection): bool
    {
        try {
            return Schema::connection($connection)->getConnection()->getDriverName() === 'pgsql';
        } catch (Throwable) {
            return false;
        }
    }

    private function addApplicationColumn(string $connection, string $table): void
    {
        if (Schema::connection($connection)->hasColumn($table, 'application_id')) {
            return;
        }

        Schema::connection($connection)->table($table, function (Blueprint $blueprint): void {
            $blueprint->string('application_id', 64)->nullable();
        });
    }

    /**
     * Tools merged from several legacy applications land on the same
     * application_id and can repeat a name; keep the oldest row per
     * (application_id, name), re-point pivot links, then delete the others.
     */
    private function dedupeToolsPerApplication(string $connection): void
    {
        if (! Schema::connection($connection)->hasTable('ai_tools')) {
            return;
        }

        $db = DB::connection($connection);
        $groups = [];

        foreach ($db->table('ai_tools')->orderBy('created_at')->orderBy('id')
            ->get(['id', 'name', 'application_id']) as $row) {
            $groups[(string) $row->application_id.'\x00'.(string) $row->name][] = $row;
        }

        $hasPivot = Schema::connection($connection)->hasTable('ai_persona_tool');

        foreach ($groups as $rows) {
            if (count($rows) < 2) {
                continue;
            }

            $keepId = (string) $rows[0]->id;
            $dropIds = array_map(static fn (object $row): string => (string) $row->id, array_slice($rows, 1));

            if ($hasPivot) {
                foreach ($dropIds as $dropId) {
                    foreach ($db->table('ai_persona_tool')->where('tool_id', $dropId)->pluck('persona_id') as $personaId) {
                        $exists = $db->table('ai_persona_tool')
                            ->where('persona_id', $personaId)
                            ->where('tool_id', $keepId)
                            ->exists();

                        if (! $exists) {
                            $db->table('ai_persona_tool')->insert(['persona_id' => $personaId, 'tool_id' => $keepId]);
                        }
                    }

                    $db->table('ai_persona_tool')->where('tool_id', $dropId)->delete();
                }
            }

            $db->table('ai_tools')->whereIn('id', $dropIds)->delete();
        }
    }

    private function addApplicationIdIndex(string $connection, string $table): void
    {
        // ai_personas: one persona per application is enforced by a UNIQUE index.
        // ai_tools: application_id + name must be unique per application, and
        // every tool query filters by application_id (compound index covers it).
        // Index names are schema-global on SQLite: keep them distinct per table.
        $isPersonaTable = $table === 'ai_personas';
        $name = $isPersonaTable ? 'ai_personas_application_id_unique' : 'ai_tools_application_name_unique';
        $columns = $isPersonaTable ? ['application_id'] : ['application_id', 'name'];

        if ($this->hasIndex($connection, $table, $name)) {
            return;
        }

        // Pre-consolidation rows can legitimately repeat application_id (the
        // consolidation runs earlier and would have failed on duplicates).
        if ($isPersonaTable) {
            $duplicates = DB::connection($connection)->table('ai_personas')
                ->select('application_id')
                ->groupBy('application_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($duplicates) {
                return;
            }
        }

        // Plain index backing every application_id filter.
        $plainName = $table.'_application_id_index';
        if (! $this->hasIndex($connection, $table, $plainName)) {
            Schema::connection($connection)->table($table, function (Blueprint $blueprint) use ($plainName): void {
                $blueprint->index('application_id', $plainName);
            });
        }

        Schema::connection($connection)->table($table, function (Blueprint $blueprint) use ($columns, $name): void {
            $blueprint->unique($columns, $name);
        });
    }

    /**
     * Choose one canonical persona deterministically (default+active, active,
     * oldest), remap every reference and union every pivot link onto it, then
     * remove the redundant personas.
     */
    private function consolidatePersonas(string $connection): void
    {
        DB::purge($connection);
        $db = DB::connection($connection);
        $keepId = $this->pickCanonicalId($db);

        if ($keepId === null) {
            return;
        }

        $db->table('ai_personas')->where('id', $keepId)->update([
            'is_default' => true,
            'is_active' => true,
        ]);

        // Everything else owned by THIS application is redundant. Rows of other
        // applications are never selected here, so they are never touched.
        $redundant = $db->table('ai_personas')
            ->where('application_id', self::APPLICATION_ID)
            ->where('id', '!=', $keepId)
            ->get(['id']);
        $redundantIds = $redundant->map(fn (object $row): string => (string) $row->id)->all();

        if ($redundantIds === []) {
            return;
        }

        foreach (self::PERSONA_REFERENCE_TABLES as $table) {
            if (! Schema::connection($connection)->hasTable($table)) {
                continue;
            }

            $db->table($table)->whereIn('persona_id', $redundantIds)
                ->update(['persona_id' => $keepId]);
        }

        if (Schema::connection($connection)->hasTable('ai_persona_tool')) {
            $linkedToolIds = $db->table('ai_persona_tool')
                ->whereIn('persona_id', $redundantIds)
                ->get()
                ->map(fn (object $link): string => (string) $link->tool_id)
                ->unique()
                ->all();

            foreach ($linkedToolIds as $toolId) {
                $exists = $db->table('ai_persona_tool')
                    ->where('persona_id', $keepId)
                    ->where('tool_id', $toolId)
                    ->exists();

                if (! $exists) {
                    $db->table('ai_persona_tool')->insert([
                        'persona_id' => $keepId,
                        'tool_id' => $toolId,
                    ]);
                }
            }

            $db->table('ai_persona_tool')->whereIn('persona_id', $redundantIds)->delete();
        }

        $db->table('ai_personas')->whereIn('id', $redundantIds)->delete();
    }

    /**
     * Deterministic canonical id for THIS application: default+active first,
     * then active, then oldest (ties broken by id). No candidate → null.
     */
    private function pickCanonicalId(ConnectionInterface $db): ?string
    {
        $rows = $db->table('ai_personas')
            ->where('application_id', self::APPLICATION_ID)
            ->get()
            ->map(static fn (object $row): object => (object) [
                'id' => (string) $row->id,
                'is_default' => (bool) ($row->is_default ?? false),
                'is_active' => (bool) ($row->is_active ?? true),
                'created_at' => (string) ($row->created_at ?? ''),
            ])
            ->all();

        if ($rows === []) {
            return null;
        }

        return (string) $this->pickCanonical($rows)->id;
    }

    /**
     * Deterministic canonical pick: default+active first, then active, then
     * oldest (ties broken by id). No candidate → null.
     *
     * @param  array<int, object>  $candidates
     */
    private function pickCanonical(array $candidates): object
    {
        $buckets = [
            fn (object $p): bool => (bool) ($p->is_default ?? false) && (bool) ($p->is_active ?? true),
            fn (object $p): bool => (bool) ($p->is_active ?? true),
        ];

        foreach ($buckets as $matches) {
            $subset = array_values(array_filter($candidates, $matches));
            if ($subset !== []) {
                usort($subset, static fn (object $a, object $b): int => strcmp(
                    (string) ($a->created_at ?? '').'|'.(string) $a->id,
                    (string) ($b->created_at ?? '').'|'.(string) $b->id
                ));

                return $subset[0];
            }
        }

        usort($candidates, static fn (object $a, object $b): int => strcmp(
            (string) ($a->created_at ?? '').'|'.(string) $a->id,
            (string) ($b->created_at ?? '').'|'.(string) $b->id
        ));

        return $candidates[0];
    }

    /**
     * Column-and-uniqueness probe that works on MySQL and SQLite without
     * relying on driver-specific introspection APIs.
     */
    private function hasIndex(string $connection, string $table, string $indexName): bool
    {
        try {
            $driver = Schema::connection($connection)->getConnection()->getDriverName();
            if ($driver === 'sqlite') {
                $rows = DB::connection($connection)->select(
                    "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ?",
                    [$table, $indexName]
                );

                return $rows !== [];
            }

            if ($driver === 'pgsql') {
                $rows = DB::connection($connection)->select(
                    'SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?',
                    [$table, $indexName]
                );

                return $rows !== [];
            }

            if ($driver === 'mysql') {
                $database = Schema::connection($connection)->getConnection()->getDatabaseName();
                $rows = DB::connection($connection)->select(
                    'SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
                    [$database, $table, $indexName]
                );

                return $rows !== [];
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    private function dropIndexIfExists(string $connection, string $table, string $indexName): void
    {
        if (! $this->hasIndex($connection, $table, $indexName)) {
            return;
        }

        if ($this->isPostgres($connection)) {
            // DDL failure must abort, not silently fall through to a drop of a
            // different object kind that would mask the real error.
            Schema::connection($connection)->table($table, function (Blueprint $blueprint) use ($indexName): void {
                $blueprint->dropUnique($indexName);
            });

            return;
        }

        try {
            Schema::connection($connection)->table($table, function (Blueprint $blueprint) use ($indexName): void {
                $blueprint->dropUnique($indexName);
            });
        } catch (Throwable) {
            Schema::connection($connection)->table($table, function (Blueprint $blueprint) use ($indexName): void {
                $blueprint->dropIndex($indexName);
            });
        }
    }
};
