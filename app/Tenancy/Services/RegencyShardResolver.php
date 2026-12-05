<?php

declare(strict_types=1);

namespace App\Tenancy\Services;

use App\Models\Platform\DatabaseShard;
use Illuminate\Support\Str;

final readonly class RegencyShardResolver
{
    public function __construct(private RegencyShardIdentifier $identifiers) {}

    public function resolve(array $location): DatabaseShard
    {
        $identifier = $this->identifiers->forRegency($location['regency_code'], $location['regency_name']);
        $connection = (string) config('tenancy.tenant_connection', 'tenant');

        return DatabaseShard::query()
            ->whereIn('status', ['active', 'provisioning'])
            ->firstOrCreate([
                'owner_app' => 'sidbm',
                'regency_code' => $location['regency_code'],
            ], [
                ...$location,
                ...$identifier,
                'public_id' => (string) Str::ulid(),
                'name' => $location['regency_name'],
                'driver' => 'mysql',
                'host' => (string) config("database.connections.{$connection}.host", '127.0.0.1'),
                'port' => (int) config("database.connections.{$connection}.port", 3306),
                'credential_reference' => 'sidbm_lazy_'.Str::lower((string) Str::ulid()),
                'placement_type' => 'shared',
                'status' => 'provisioning',
            ]);
    }
}
