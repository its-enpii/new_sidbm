<?php

declare(strict_types=1);

namespace App\Tenancy\Services;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\ShardRuntimeCredential;
use App\Tenancy\Contracts\ShardDatabaseProvisioner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class ShardProvisioningService
{
    public function __construct(
        private ShardDatabaseProvisioner $databases,
        private ShardConnectionManager $connections,
    ) {}

    public function provision(DatabaseShard $shard): void
    {
        $shard->refresh();
        if ($shard->status === 'active') {
            return;
        }

        $credential = ShardRuntimeCredential::query()->firstOrCreate(['shard_id' => $shard->row_id], [
            'reference' => $shard->credential_reference,
            'username' => 'sidbm_s_'.substr(hash('sha256', (string) $shard->database_name), 0, 24),
            'host' => (string) config('tenancy.provisioning_user_host', '%'),
            'password' => Str::random(64),
        ]);

        try {
            DB::connection((string) config('tenancy.platform_connection', 'platform'))->transaction(function () use ($shard, $credential): void {
                $locked = DatabaseShard::query()->lockForUpdate()->findOrFail($shard->row_id);
                if ($locked->status === 'active') {
                    return;
                }
                if ($locked->status !== 'provisioning') {
                    throw new RuntimeException("Shard [{$locked->code}] is not provisioning.");
                }

                $this->databases->provision($locked, $credential);
                $this->connections->connect($locked);
                $exitCode = Artisan::call('migrate', [
                    '--database' => (string) config('tenancy.tenant_connection', 'tenant'),
                    '--path' => (string) config('tenancy.shard_migration_path', 'database/migrations/shard'),
                    '--force' => true,
                ]);
                if ($exitCode !== 0) {
                    throw new RuntimeException("Shard [{$locked->code}] migrations failed (exit {$exitCode}): ".Artisan::output());
                }

                $locked->forceFill(['status' => 'active', 'provisioned_at' => now()])->save();
            });
        } finally {
            $this->connections->disconnect();
        }

        $shard->refresh();
    }
}
