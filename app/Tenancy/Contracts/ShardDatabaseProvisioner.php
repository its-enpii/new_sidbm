<?php

declare(strict_types=1);

namespace App\Tenancy\Contracts;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\ShardRuntimeCredential;

interface ShardDatabaseProvisioner
{
    public function provision(DatabaseShard $shard, ShardRuntimeCredential $credential): void;
}
