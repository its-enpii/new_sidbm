<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Http\Requests\StoreTenantRequest;
use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\User;
use App\Services\TenantRegistrationService;
use App\Tenancy\Services\RegencyLocationResolver;
use App\Tenancy\Services\RegencyShardResolver;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\RegencyShardTestCase;

final class LazyRegencyShardTest extends RegencyShardTestCase
{
    public function test_registration_reuses_the_regency_shard_and_separates_other_regencies(): void
    {
        $registration = app(TenantRegistrationService::class);
        $first = $registration->register($this->registrationData('330819'));
        $second = $registration->register($this->registrationData('330801'));
        $third = $registration->register($this->registrationData('331501'));

        $this->assertSame($first->placement->shard_id, $second->placement->shard_id);
        $this->assertNotSame($first->placement->shard_id, $third->placement->shard_id);
        $this->assertSame(2, DatabaseShard::query()->count());
        foreach ([$first, $second, $third] as $tenant) {
            $this->assertSame('active', $tenant->status);
            $this->assertSame('33', $tenant->province_code);
            $this->assertSame(substr($tenant->district_code, 0, 4), $tenant->regency_code);
        }
        foreach ([[$first, '3308', 'magelang', 'KABUPATEN MAGELANG'], [$third, '3315', 'grobogan', 'KAB. GROBOGAN']] as [$tenant, $code, $slug, $name]) {
            $shard = $tenant->placement->shard;
            $this->assertSame($slug, $shard->code);
            $this->assertSame('sidbm_shard_'.$slug, $shard->database_name);
            $this->assertSame($code, $shard->regency_code);
            $this->assertSame($name, $shard->regency_name);
            $this->assertSame('33', $shard->province_code);
            $this->assertSame('JAWA TENGAH', $shard->province_name);
            $this->assertSame('sidbm', $shard->owner_app);
            $this->assertSame('mysql', $shard->driver);
            $this->assertSame('shard.test', $shard->host);
            $this->assertSame(3307, $shard->port);
            $this->assertSame('active', $shard->status);
            $this->assertNotNull($shard->provisioned_at);
        }
        $this->assertCount(2, $this->databases->databases);
        $this->assertCount(2, $this->databases->users);
        $this->assertSame(2, $this->databases->calls);
    }

    public function test_a_shard_owned_by_another_application_is_not_reused(): void
    {
        $location = app(RegencyLocationResolver::class)->fromRegency('3308');
        DatabaseShard::query()->create([
            ...$location,
            'public_id' => (string) Str::ulid(), 'code' => 'magelang', 'name' => 'Other app',
            'owner_app' => 'other', 'host' => 'shard.test', 'port' => 3307,
            'database_name' => 'another_app_shard_magelang', 'credential_reference' => 'other', 'status' => 'active',
        ]);

        $shard = app(RegencyShardResolver::class)->resolve($location);

        $this->assertSame('sidbm', $shard->owner_app);
        $this->assertSame('3308', $shard->regency_code);
        $this->assertSame('magelang', $shard->code);
        $this->assertSame('sidbm_shard_magelang', $shard->database_name);
        $this->assertSame('provisioning', $shard->status);
        $this->assertSame(2, DatabaseShard::query()->count());
    }

    public function test_unknown_regency_leaves_no_shard_or_tenant(): void
    {
        try {
            app(TenantRegistrationService::class)->register($this->registrationData('339901'));
            $this->fail('Unknown regency was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Unknown regency [3399]', $exception->getMessage());
        }

        $this->assertSame(0, DatabaseShard::query()->count());
        $this->assertSame(0, Tenant::query()->count());
        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, $this->databases->calls);
    }

    public function test_an_unknown_fallback_regency_also_leaves_no_records(): void
    {
        $this->regionalApiUnavailable = true;
        try {
            app(TenantRegistrationService::class)->register($this->registrationData('339901'));
            $this->fail('Unknown fallback regency was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, DatabaseShard::query()->count());
            $this->assertSame(0, Tenant::query()->count());
            $this->assertSame(0, $this->databases->calls);
        }
    }

    public function test_existing_active_legacy_shard_keeps_its_database_name(): void
    {
        $location = app(RegencyLocationResolver::class)->fromRegency('3308');
        $legacy = DatabaseShard::query()->create([
            ...$location,
            'public_id' => (string) Str::ulid(), 'code' => 'dbm', 'name' => 'Legacy DBM',
            'owner_app' => 'sidbm', 'host' => 'shard.test', 'port' => 3307,
            'database_name' => 'sidbm_shard_dbm', 'credential_reference' => 'legacy', 'status' => 'active',
        ]);

        $resolved = app(RegencyShardResolver::class)->resolve($location);

        $this->assertSame($legacy->row_id, $resolved->row_id);
        $this->assertSame('dbm', $resolved->code);
        $this->assertSame('sidbm_shard_dbm', $resolved->database_name);
        $this->assertSame('3308', $resolved->regency_code);
        $this->assertSame(1, DatabaseShard::query()->count());
        $this->assertSame(0, $this->databases->calls);
    }

    public function test_synthetic_fallback_names_cannot_create_a_shard(): void
    {
        $this->regionalApiUnavailable = true;
        try {
            app(TenantRegistrationService::class)->register($this->registrationData('110101'));
            $this->fail('A synthetic fallback regency was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Unknown regency [1101]', $exception->getMessage());
            $this->assertSame(0, DatabaseShard::query()->count());
            $this->assertSame(0, Tenant::query()->count());
        }
    }

    public function test_mismatched_region_and_unknown_district_are_rejected_before_writing(): void
    {
        foreach ([['district_code' => '330819', 'regency_code' => '3315'], ['district_code' => '330899'], ['district_code' => '330819', 'province_code' => '32']] as $override) {
            try {
                app(TenantRegistrationService::class)->register([...$this->registrationData('330819'), ...$override]);
                $this->fail('Invalid hierarchy was accepted.');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, DatabaseShard::query()->count());
                $this->assertSame(0, Tenant::query()->count());
            }
        }
    }

    public function test_duplicate_shard_slug_is_rejected_by_the_database(): void
    {
        $registration = app(TenantRegistrationService::class);
        $registration->register($this->registrationData('330819'));

        try {
            $registration->register($this->registrationData('337101'));
            $this->fail('Duplicate shard code was accepted.');
        } catch (QueryException) {
            $this->assertSame(1, DatabaseShard::query()->count());
            $this->assertSame('3308', DatabaseShard::query()->sole()->regency_code);
            $this->assertSame(1, Tenant::query()->count());
        }
    }

    public function test_api_failure_uses_the_existing_fallback_dataset(): void
    {
        $this->regionalApiUnavailable = true;
        $tenant = app(TenantRegistrationService::class)->register($this->registrationData('330101'));

        $this->assertSame('33', $tenant->province_code);
        $this->assertSame('3301', $tenant->regency_code);
        $this->assertSame('cilacap', $tenant->placement->shard->code);
        $this->assertSame('sidbm_shard_cilacap', $tenant->placement->shard->database_name);
        $this->assertSame('KABUPATEN CILACAP', $tenant->placement->shard->regency_name);
    }

    public function test_legacy_dotted_regency_is_normalized_during_registration(): void
    {
        $tenant = app(TenantRegistrationService::class)->register([
            ...$this->registrationData('330819'), 'regency_code' => '33.08', 'province_code' => '33',
        ]);

        $this->assertSame('3308', $tenant->regency_code);
        $this->assertSame('3308', $tenant->placement->shard->regency_code);
    }

    public function test_only_superadmin_can_submit_registration(): void
    {
        $user = User::query()->create([
            'public_id' => (string) Str::ulid(), 'name' => 'Member', 'username' => 'member',
            'email' => 'member@example.test', 'phone' => '081300000001', 'password' => 'password',
            'status' => 'active', 'is_superadmin' => false,
        ]);
        $request = new StoreTenantRequest;
        $request->setUserResolver(fn () => $user);
        $this->assertFalse($request->authorize());
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->actingAs($user)->post('/admin/tenants', [
            ...$this->registrationData('330819'), 'province_code' => '33', 'regency_code' => '3308',
        ])->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertSame(0, Tenant::query()->count());
        $this->assertSame(0, DatabaseShard::query()->count());

        $user->forceFill(['is_superadmin' => true])->save();
        $this->assertTrue($request->authorize());
        $this->actingAs($user)->post('/admin/tenants', [
            ...$this->registrationData('330819'), 'province_code' => '33', 'regency_code' => '3308',
        ])->assertRedirect();
        $tenant = Tenant::query()->sole();
        $this->assertSame('3308', $tenant->regency_code);
        $this->assertSame('active', $tenant->status);
        $this->assertSame('magelang', $tenant->placement->shard->code);
        $this->assertSame('sidbm_shard_magelang', $tenant->placement->shard->database_name);
    }
}
