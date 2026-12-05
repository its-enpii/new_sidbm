<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Tenancy\Contracts\ShardDatabaseProvisioner;
use App\Tenancy\TenantContext;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;
use RuntimeException;
use Tests\TestCase;

abstract class RegencyShardTestCase extends TestCase
{
    protected FakeShardDatabaseProvisioner $databases;

    protected bool $regionalApiUnavailable = false;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.platform.driver', 'sqlite');
        config()->set('database.connections.platform.url', null);
        config()->set('database.connections.platform.database', ':memory:');
        config()->set('database.connections.rag.driver', 'sqlite');
        config()->set('database.connections.rag.url', null);
        config()->set('database.connections.rag.database', ':memory:');
        DB::purge('platform');
        DB::purge('rag');
        $exitCode = Artisan::call('migrate:fresh', [
            '--database' => 'platform',
            '--path' => 'database/migrations/platform',
            '--force' => true,
        ]);
        $this->assertSame(0, $exitCode, Artisan::output());
        $this->assertGreaterThan(0, DB::connection('platform')->table('migrations')->count());
        config()->set('database.connections.tenant.host', 'shard.test');
        config()->set('database.connections.tenant.port', 3307);
        $this->databases = new FakeShardDatabaseProvisioner;
        $this->app->instance(ShardDatabaseProvisioner::class, $this->databases);
        $databases = $this->databases;
        DB::extend('mysql', static function (array $config) use ($databases): SQLiteConnection {
            $path = $databases->databases[$config['database']] ?? throw new RuntimeException('Unprovisioned test shard.');
            $pdo = new PDO('sqlite:'.$path);
            $pdo->exec('PRAGMA foreign_keys = ON');

            return new SQLiteConnection($pdo, $path, '', [
                'driver' => 'sqlite',
                'database' => $path,
                'name' => 'tenant',
                'foreign_key_constraints' => true,
            ]);
        });
        Cache::flush();
        $this->fakeRegions();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();
        DB::purge('tenant');
        DB::purge('platform');
        DB::purge('rag');
        if (isset($this->databases)) {
            $this->databases->cleanup();
        }
        parent::tearDown();
    }

    protected function registrationData(string $districtCode): array
    {
        return [
            'name' => 'Tenant '.$districtCode,
            'district_code' => $districtCode,
            'user_name' => 'Admin '.$districtCode,
            'username' => 'admin_'.$districtCode,
            'email' => 'admin_'.$districtCode.'@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ];
    }

    protected function fakeRegions(): void
    {
        Http::fake(function (Request $request) {
            if ($this->regionalApiUnavailable) {
                return Http::response([], 503);
            }

            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $data = match (true) {
                $path === '/provinces' => [['code' => '33', 'name' => 'JAWA TENGAH']],
                $path === '/regencies/33' => [
                    ['code' => '3308', 'name' => 'KABUPATEN MAGELANG'],
                    ['code' => '3315', 'name' => 'KAB. GROBOGAN'],
                    ['code' => '3371', 'name' => 'KOTA MAGELANG'],
                ],
                str_starts_with($path, '/districts/') => array_map(
                    static fn (string $suffix): array => ['code' => basename($path).$suffix, 'name' => 'KECAMATAN '.$suffix],
                    ['01', '02', '19'],
                ),
                default => [],
            };

            return Http::response(['data' => $data]);
        });
    }
}
