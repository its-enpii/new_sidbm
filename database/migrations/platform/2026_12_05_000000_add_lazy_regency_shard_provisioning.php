<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection((string) config('tenancy.platform_connection', 'platform'));
        $schema->table('database_shards', function (Blueprint $table): void {
            $table->string('code', 52)->change();
        });

        if (! $schema->hasColumn('database_shards', 'provisioned_at')) {
            $schema->table('database_shards', function (Blueprint $table): void {
                $table->dateTime('provisioned_at')->nullable();
            });
        }

        foreach ($schema->getIndexes('database_shards') as $index) {
            if ($index['unique'] && $index['columns'] === ['code']) {
                $schema->table('database_shards', fn (Blueprint $table) => $table->dropUnique($index['name']));
            }
        }
        $hasCodeIndex = collect($schema->getIndexes('database_shards'))->contains(
            fn (array $index): bool => $index['unique'] && $index['columns'] === ['owner_app', 'code'],
        );
        if (! $hasCodeIndex) {
            $schema->table('database_shards', function (Blueprint $table): void {
                $table->unique(['owner_app', 'code'], 'sidbm_shard_owner_code_unique');
            });
        }

        $hasRegencyIndex = collect($schema->getIndexes('database_shards'))->contains(
            fn (array $index): bool => $index['unique'] && $index['columns'] === ['owner_app', 'regency_code'],
        );
        if (! $hasRegencyIndex) {
            $schema->table('database_shards', function (Blueprint $table): void {
                $table->unique(['owner_app', 'regency_code'], 'sidbm_shard_owner_regency_unique');
            });
        }

        if (! $schema->hasTable('sidbm_shard_credentials')) {
            $schema->create('sidbm_shard_credentials', function (Blueprint $table): void {
                $table->bigIncrements('row_id');
                $table->unsignedBigInteger('shard_id')->unique();
                $table->string('reference', 150)->unique();
                $table->string('username', 32);
                $table->string('host', 255)->default('%');
                $table->text('password');
                $table->timestamps();
                $table->foreign('shard_id')->references('row_id')->on('database_shards')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection((string) config('tenancy.platform_connection', 'platform'));
        $schema->dropIfExists('sidbm_shard_credentials');
    }
};
