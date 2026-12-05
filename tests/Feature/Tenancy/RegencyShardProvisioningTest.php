<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\ShardRuntimeCredential;
use App\Models\Platform\Tenant;
use App\Services\TenantRegistrationService;
use App\Tenancy\Services\ConfigShardCredentialProvider;
use App\Tenancy\Services\RegencyLocationResolver;
use App\Tenancy\Services\RegencyShardResolver;
use App\Tenancy\Services\ShardConnectionManager;
use App\Tenancy\Services\ShardProvisioningService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\RegencyShardTestCase;

final class RegencyShardProvisioningTest extends RegencyShardTestCase
{
    public function test_repeated_and_resumed_provisioning_adopts_one_database_and_user(): void
    {
        $shard = app(RegencyShardResolver::class)->resolve(app(RegencyLocationResolver::class)->fromRegency('3308'));
        $provisioner = app(ShardProvisioningService::class);
        $provisioner->provision($shard);
        $credential = ShardRuntimeCredential::query()->sole();
        $password = $credential->password;

        $this->assertNotSame($password, DB::connection('platform')->table('sidbm_shard_credentials')->value('password'));
        $this->assertArrayNotHasKey('password', $credential->toArray());
        $this->assertSame(['username' => $credential->username, 'password' => $password], app(ConfigShardCredentialProvider::class)->credentialsFor($shard));
        $provisioner->provision($shard->fresh());
        $this->assertSame(1, $this->databases->calls);

        $shard->forceFill(['status' => 'provisioning', 'provisioned_at' => null])->save();
        config()->set('tenancy.provisioning_user_host', 'changed.example.test');
        $provisioner->provision($shard);

        $this->assertSame(1, DatabaseShard::query()->count());
        $this->assertSame(1, ShardRuntimeCredential::query()->count());
        $this->assertCount(1, $this->databases->databases);
        $this->assertCount(1, $this->databases->users);
        $this->assertSame($password, ShardRuntimeCredential::query()->sole()->password);
        $this->assertSame('%', ShardRuntimeCredential::query()->sole()->host);
        $this->assertSame('active', $shard->fresh()->status);
        $this->assertSame('3308', $shard->regency_code);
        $this->assertSame('magelang', $shard->code);
        $this->assertSame('sidbm_shard_magelang', $shard->database_name);
        $this->assertNotNull($shard->provisioned_at);
        app(ShardConnectionManager::class)->connect($shard);
        $this->assertTrue(DB::connection('tenant')->getSchemaBuilder()->hasTable('tenant_registry'));
        $this->assertGreaterThan(0, DB::connection('tenant')->table('migrations')->count());
    }

    public function test_partial_failure_preserves_original_error_and_credentials_for_resume(): void
    {
        $original = new RuntimeException('GRANT denied by database server.');
        $this->databases->failure = $original;

        try {
            app(TenantRegistrationService::class)->register($this->registrationData('330819'));
            $this->fail('Provisioning failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame($original, $exception->getPrevious());
            $this->assertStringContainsString('GRANT denied', $exception->getMessage());
        }

        $shard = DatabaseShard::query()->sole();
        $password = ShardRuntimeCredential::query()->sole()->password;
        $this->assertSame('provisioning', $shard->status);
        $this->assertNull($shard->provisioned_at);
        $this->assertSame('provisioning_failed', Tenant::query()->sole()->status);
        $this->assertSame('3308', Tenant::query()->sole()->regency_code);

        $this->databases->failure = null;
        $tenant = app(TenantRegistrationService::class)->register($this->registrationData('330801'));

        $this->assertSame('active', $tenant->status);
        $this->assertSame($shard->row_id, $tenant->placement->shard_id);
        $this->assertSame('active', $shard->fresh()->status);
        $this->assertSame(1, DatabaseShard::query()->count());
        $this->assertCount(1, $this->databases->databases);
        $this->assertCount(1, $this->databases->users);
        $this->assertSame($password, ShardRuntimeCredential::query()->sole()->password);
    }

    public function test_migration_failure_never_activates_the_shard_or_tenant(): void
    {
        Artisan::shouldReceive('call')->once()->with('migrate', [
            '--database' => 'tenant', '--path' => 'database/migrations/shard', '--force' => true,
        ])->andReturn(1);
        Artisan::shouldReceive('output')->andReturn('Broken shard migration.');

        try {
            app(TenantRegistrationService::class)->register($this->registrationData('330819'));
            $this->fail('Migration failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Broken shard migration.', $exception->getMessage());
        }

        $this->assertSame('provisioning', DatabaseShard::query()->sole()->status);
        $this->assertNull(DatabaseShard::query()->sole()->provisioned_at);
        $this->assertSame('provisioning_failed', Tenant::query()->sole()->status);
        $this->assertSame(1, ShardRuntimeCredential::query()->count());
    }

    public function test_legacy_configuration_credentials_remain_supported(): void
    {
        config()->set('tenancy.shard_credentials.legacy', ['username' => 'old_runtime', 'password' => 'old_secret']);
        $shard = new DatabaseShard(['driver' => 'mysql', 'credential_reference' => 'legacy']);

        $this->assertSame(['username' => 'old_runtime', 'password' => 'old_secret'], app(ConfigShardCredentialProvider::class)->credentialsFor($shard));
    }

    public function test_shard_migrations_never_migrate_another_app_with_the_same_code(): void
    {
        $shard = app(RegencyShardResolver::class)->resolve(app(RegencyLocationResolver::class)->fromRegency('3308'));
        app(ShardProvisioningService::class)->provision($shard);
        $other = DatabaseShard::query()->create([
            'public_id' => (string) Str::ulid(), 'code' => 'magelang', 'name' => 'Other app',
            'owner_app' => 'other', 'host' => 'shard.test', 'port' => 3307,
            'database_name' => 'other_shard_magelang', 'credential_reference' => 'not-sidbm',
            'regency_code' => '3308', 'status' => 'active',
        ]);

        $this->artisan('tenancy:migrate-shards', ['--shard' => 'magelang', '--force' => true])->assertSuccessful();

        $versions = DB::connection('platform')->table('shard_schema_versions');
        $this->assertSame('completed', $versions->where('shard_id', $shard->row_id)->value('status'));
        $this->assertSame(0, DB::connection('platform')->table('shard_schema_versions')->where('shard_id', $other->row_id)->count());
        $this->assertSame('active', $other->fresh()->status);
        $this->assertSame('other_shard_magelang', $other->database_name);
        $this->assertSame(1, $this->databases->calls);
    }
}
