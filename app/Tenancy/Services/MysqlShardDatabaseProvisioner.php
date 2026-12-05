<?php

declare(strict_types=1);

namespace App\Tenancy\Services;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\ShardRuntimeCredential;
use App\Tenancy\Contracts\ShardDatabaseProvisioner;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final readonly class MysqlShardDatabaseProvisioner implements ShardDatabaseProvisioner
{
    public function __construct(private RegencyShardIdentifier $identifiers) {}

    public function provision(DatabaseShard $shard, ShardRuntimeCredential $credential): void
    {
        $database = (string) $shard->database_name;
        $this->identifiers->assertDatabaseName($database);
        if (! preg_match('/\A[a-z0-9_]{1,32}\z/', (string) $credential->username)) {
            throw new InvalidArgumentException('Unsafe shard runtime username.');
        }

        $connection = (string) config('tenancy.provisioning_connection', 'platform');
        $admin = DB::build([
            ...config("database.connections.{$connection}", []),
            'driver' => 'mysql',
            'url' => null,
            'database' => null,
            'unix_socket' => '',
            'host' => (string) $shard->host,
            'port' => (int) $shard->port,
        ]);
        $secret = (string) $credential->password;
        $password = null;

        try {
            $admin->disableQueryLog();
            $admin->unsetEventDispatcher();
            $pdo = $admin->getPdo();
            $account = $pdo->quote((string) $credential->username).'@'.$pdo->quote((string) $credential->host);
            $password = $pdo->quote($secret);
            $grantDatabase = addcslashes($database, '_%');

            $admin->statement("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
            $admin->statement("CREATE USER IF NOT EXISTS {$account} IDENTIFIED BY {$password}");
            $admin->statement("ALTER USER {$account} IDENTIFIED BY {$password}");
            $admin->statement("GRANT ALL PRIVILEGES ON `{$grantDatabase}`.* TO {$account}");
        } catch (QueryException $exception) {
            throw new RuntimeException(
                str_replace(array_filter([$secret, $password]), '[REDACTED]', $exception->getMessage()),
                (int) $exception->getCode(),
            );
        } finally {
            $admin->disconnect();
        }
    }
}
