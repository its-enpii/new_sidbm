<?php

declare(strict_types=1);

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\License;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantPlacement;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use RuntimeException;

$root = dirname(__DIR__, 2);
$fixture = $root.'/storage/framework/testing/enstudio-fixture';

if (! is_dir($fixture) && ! mkdir($fixture, 0777, true) && ! is_dir($fixture)) {
    throw new RuntimeException("Unable to create {$fixture}");
}

$platform = $fixture.'/platform.sqlite';
$tenant = $fixture.'/tenant.sqlite';
$port = getenv('ENSTUDIO_FIXTURE_PORT') ?: '47391';

foreach ([$platform, $tenant] as $database) {
    foreach ([$database, $database.'-wal', $database.'-shm', $database.'-journal'] as $stale) {
        if (file_exists($stale) && ! unlink($stale)) {
            throw new RuntimeException("Unable to remove {$stale}");
        }
    }
    if (! file_exists($database)) {
        touch($database);
    }
}

putenv('APP_ENV=local');
putenv("APP_URL=http://127.0.0.1:{$port}");
putenv('APP_KEY=base64:eZlIBcyZatOUgPCVJxfTGWf/uQioFmDQ906ttBjQu8Y=');
putenv('CACHE_STORE=array');
putenv('SESSION_DRIVER=cookie');
putenv('QUEUE_CONNECTION=sync');
putenv('PLATFORM_DB_DRIVER=sqlite');
putenv("PLATFORM_DB_DATABASE={$platform}");
putenv('TENANT_DB_DRIVER=sqlite');
putenv("TENANT_DB_DATABASE={$tenant}");
putenv('RAG_DB_CONNECTION=sqlite');
putenv("RAG_DB_DATABASE={$platform}");

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$run = static function (string $command, array $arguments = []): void {
    $exit = Artisan::call($command, $arguments);
    if ($exit !== 0) {
        fwrite(STDERR, Artisan::output());

        throw new RuntimeException("{$command} failed with exit code {$exit}");
    }
};

$run('migrate:fresh', [
    '--database' => 'platform',
    '--path' => 'database/migrations/platform',
    '--force' => true,
]);

$shard = DatabaseShard::query()->create([
    'public_id' => (string) Str::ulid(),
    'code' => 'local',
    'name' => 'Local Development Shard',
    'driver' => 'sqlite',
    'host' => '127.0.0.1',
    'port' => 3306,
    'database_name' => $tenant,
    'credential_reference' => 'local',
    'placement_type' => 'shared',
    'status' => 'active',
]);

$tenantModel = Tenant::query()->create([
    'public_id' => (string) Str::ulid(),
    'code' => 'local',
    'name' => 'Local Development Tenant',
    'status' => 'active',
    'timezone' => 'Asia/Jakarta',
    'metadata' => ['domains' => ['127.0.0.1', 'localhost']],
]);

(new License)->setConnection('platform')->newQuery()->create([
    'tenant_id' => $tenantModel->row_id,
    'secret_hash' => hash('sha256', random_bytes(32)),
    'is_active' => true,
    'expires_at' => now()->addYear(),
]);

TenantPlacement::query()->create([
    'tenant_id' => $tenantModel->row_id,
    'shard_id' => $shard->row_id,
    'status' => 'active',
    'placed_at' => now(),
]);

$run('tenancy:migrate-shards', ['--shard' => 'local', '--force' => true]);
$run('tenancy:sync-registry', ['--shard' => 'local', '--tenant' => 'local']);
$run('sidbm:provision-dev-user', [
    '--username' => 'dev',
    '--email' => 'dev@example.test',
    '--password' => 'password',
    '--tenant' => 'local',
]);

fwrite(STDOUT, "EnStudio fixture ready\n");
