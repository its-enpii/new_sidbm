<?php

declare(strict_types=1);

namespace Tests\Feature\Licensing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Migrasi `2026_11_02_100000_create_billing_entitlement_tables`
 * harus menggeser unique tenant-only ke composite TANPA memutus FK yang
 * menopang `licenses_tenant_id_unique` (MySQL error 1553).
 */
final class LicenseMigrationForeignKeyIndexTest extends TestCase
{
    private const MIGRATION = 'database/migrations/platform/2026_11_02_100000_create_billing_entitlement_tables.php';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['platform'] as $connection) {
            DB::purge($connection);
            $database = (string) config("database.connections.{$connection}.database");
            if (! str_contains($database, 'test') && $database !== ':memory:') {
                throw new \RuntimeException('Test requires a test database.');
            }
        }

        $platform = Schema::connection('platform');
        $platform->dropIfExists('licenses');
        $platform->dropIfExists('applications');

        $platform->create('applications', function ($table): void {
            $table->bigIncrements('id');
            $table->string('slug', 80)->unique();
            $table->string('name', 150);
            $table->timestamps();
        });

        $platform->create('licenses', function ($table): void {
            $table->bigIncrements('row_id');
            $table->unsignedBigInteger('tenant_id');
            $table->string('secret_hash', 255)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();

            $table->unique('tenant_id');
            $table->foreign('tenant_id')->references('row_id')->on('tenants')->cascadeOnDelete();
        });

        DB::connection('platform')->table('applications')->insert([
            'id' => 7,
            'slug' => 'sidbm',
            'name' => 'SIDBM',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::connection('platform')->table('licenses')->insert([
            'row_id' => 1,
            'tenant_id' => 991001,
            'secret_hash' => hash('sha256', 'secret'),
            'is_active' => true,
            'expires_at' => now()->addYear(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_shift_drops_tenant_unique_without_dropping_foreign_key(): void
    {
        $this->runMigration();
        $this->runMigration();

        $indexes = collect(Schema::connection('platform')->getIndexes('licenses'));

        if (DB::connection('platform')->getDriverName() === 'mysql') {
            $this->assertTrue($indexes->contains(fn (array $i): bool => ! ($i['unique'] ?? false) && ($i['columns'] ?? []) === ['tenant_id']));
        }
        $this->assertTrue(collect(Schema::connection('platform')->getIndexes('licenses'))
            ->doesntContain(fn (array $i): bool => ($i['unique'] ?? false) && ($i['columns'] ?? []) === ['tenant_id']));
        $this->assertTrue(collect(Schema::connection('platform')->getForeignKeys('licenses'))
            ->contains(fn (array $fk): bool => ($fk['columns'] ?? []) === ['tenant_id'] && ($fk['foreign_table'] ?? null) === 'tenants'));

        $row = DB::connection('platform')->table('licenses')->where('row_id', 1)->first();
        $this->assertNotNull($row);
        $this->assertSame(991001, (int) $row->tenant_id);

        $platform = Schema::connection('platform');
        $platform->dropIfExists('licenses');
        $platform->dropIfExists('applications');
    }

    private function runMigration(): void
    {
        (require base_path(self::MIGRATION))->up();
    }
}
