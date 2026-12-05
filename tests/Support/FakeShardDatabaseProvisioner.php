<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\ShardRuntimeCredential;
use App\Tenancy\Contracts\ShardDatabaseProvisioner;
use RuntimeException;
use Throwable;

final class FakeShardDatabaseProvisioner implements ShardDatabaseProvisioner
{
    public array $databases = [];

    public array $users = [];

    public int $calls = 0;

    public ?Throwable $failure = null;

    public function provision(DatabaseShard $shard, ShardRuntimeCredential $credential): void
    {
        $this->calls++;
        $this->databases[$shard->database_name] ??= tempnam(sys_get_temp_dir(), 'sidbm_lane1_test_');
        $account = $credential->username.'@'.$credential->host;
        if (isset($this->users[$account]) && $this->users[$account] !== $credential->password) {
            throw new RuntimeException('Retry changed an existing runtime password.');
        }
        $this->users[$account] ??= $credential->password;

        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    public function cleanup(): void
    {
        foreach ($this->databases as $path) {
            @unlink($path);
        }
    }
}
