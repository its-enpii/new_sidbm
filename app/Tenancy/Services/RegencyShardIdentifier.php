<?php

declare(strict_types=1);

namespace App\Tenancy\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class RegencyShardIdentifier
{
    public function forRegency(string $regencyCode, string $regencyName): array
    {
        if (! preg_match('/\A[0-9]{4}\z/', $regencyCode)) {
            throw new InvalidArgumentException('Regency code must contain four digits.');
        }

        $name = strtolower(Str::ascii(trim($regencyName)));
        $name = preg_replace('/\A(?:kabupaten|kab|kota)(?:[.\s]+|\z)/', '', $name);
        $code = trim((string) preg_replace('/[^a-z0-9]+/', '_', (string) $name), '_');
        $code = rtrim(substr($code, 0, 52), '_');

        if ($code === '' || in_array($code, [
            'local', 'dbm', 'default', 'platform', 'mysql',
            'information_schema', 'performance_schema', 'sys',
        ], true)) {
            throw new InvalidArgumentException('Empty or reserved shard code.');
        }

        $databaseName = 'sidbm_shard_'.$code;
        $this->assertDatabaseName($databaseName);

        return ['code' => $code, 'database_name' => $databaseName];
    }

    public function assertDatabaseName(string $databaseName): void
    {
        if (! preg_match('/\Asidbm_shard_[a-z0-9_]+\z/', $databaseName) || strlen($databaseName) > 64) {
            throw new InvalidArgumentException('Unsafe SIDBM shard database identifier.');
        }
    }
}
