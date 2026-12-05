<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\ShardRuntimeCredential;
use App\Tenancy\Services\MysqlShardDatabaseProvisioner;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Mockery;
use PDO;
use PDOException;
use RuntimeException;
use Tests\TestCase;

final class MysqlShardDatabaseProvisionerTest extends TestCase
{
    public function test_mysql_ddl_is_idempotent_and_grants_only_the_target_database(): void
    {
        config()->set('database.connections.platform.url', 'mysql://ignored/url');
        config()->set('database.connections.platform.unix_socket', '/ignored/platform.sock');
        $statements = [];
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('disableQueryLog')->twice();
        $connection->shouldReceive('unsetEventDispatcher')->twice();
        $connection->shouldReceive('getPdo')->twice()->andReturn(new PDO('sqlite::memory:'));
        $connection->shouldReceive('statement')->times(8)->andReturnUsing(function (string $sql) use (&$statements): bool {
            $statements[] = $sql;

            return true;
        });
        $connection->shouldReceive('disconnect')->twice();
        DB::shouldReceive('build')->twice()->withArgs(function (array $config): bool {
            return $config['driver'] === 'mysql' && $config['host'] === 'shard.test'
                && $config['port'] === 3307 && $config['database'] === null
                && $config['url'] === null && $config['unix_socket'] === '';
        })->andReturn($connection);
        $shard = new DatabaseShard(['database_name' => 'sidbm_shard_magelang', 'host' => 'shard.test', 'port' => 3307]);
        $credential = new ShardRuntimeCredential(['username' => 'sidbm_s_test', 'host' => '%', 'password' => 'persisted-secret']);
        $provisioner = app(MysqlShardDatabaseProvisioner::class);

        $provisioner->provision($shard, $credential);
        $provisioner->provision($shard, $credential);

        $this->assertSame(array_slice($statements, 0, 4), array_slice($statements, 4));
        $this->assertSame('CREATE DATABASE IF NOT EXISTS `sidbm_shard_magelang` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci', $statements[0]);
        $this->assertSame("CREATE USER IF NOT EXISTS 'sidbm_s_test'@'%' IDENTIFIED BY 'persisted-secret'", $statements[1]);
        $this->assertSame("ALTER USER 'sidbm_s_test'@'%' IDENTIFIED BY 'persisted-secret'", $statements[2]);
        $this->assertSame("GRANT ALL PRIVILEGES ON `sidbm\\_shard\\_magelang`.* TO 'sidbm_s_test'@'%'", $statements[3]);
    }

    public function test_account_ddl_failure_redacts_password_and_disconnects(): void
    {
        $secret = 'never-log-this-password';
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('disableQueryLog')->once();
        $connection->shouldReceive('unsetEventDispatcher')->once();
        $connection->shouldReceive('getPdo')->once()->andReturn(new PDO('sqlite::memory:'));
        $connection->shouldReceive('statement')->once()->ordered()->andReturnTrue();
        $connection->shouldReceive('statement')->once()->ordered()->andThrow(new QueryException(
            'admin', "CREATE USER IDENTIFIED BY '{$secret}'", [], new PDOException('Account DDL denied.'),
        ));
        $connection->shouldReceive('disconnect')->once();
        DB::shouldReceive('build')->once()->andReturn($connection);

        try {
            app(MysqlShardDatabaseProvisioner::class)->provision(
                new DatabaseShard(['database_name' => 'sidbm_shard_magelang', 'host' => 'shard.test', 'port' => 3307]),
                new ShardRuntimeCredential(['username' => 'sidbm_s_test', 'host' => '%', 'password' => $secret]),
            );
            $this->fail('Account DDL error was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Account DDL denied.', $exception->getMessage());
            $this->assertStringNotContainsString($secret, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }
}
