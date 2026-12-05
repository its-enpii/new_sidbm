<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Tenancy\Services\RegencyShardIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegencyShardIdentifierTest extends TestCase
{
    #[DataProvider('regencyNames')]
    public function test_names_become_safe_identifiers(string $name, string $expected): void
    {
        $identifier = (new RegencyShardIdentifier)->forRegency('3308', $name);

        $this->assertSame($expected, $identifier['code']);
        $this->assertSame('sidbm_shard_'.$expected, $identifier['database_name']);
        $this->assertMatchesRegularExpression('/\A[a-z0-9_]+\z/', $identifier['code']);
    }

    public static function regencyNames(): array
    {
        return [
            ['KAB. Magelang', 'magelang'],
            ['KABUPATEN MAGELANG', 'magelang'],
            ['KOTA Jakarta. Selatan', 'jakarta_selatan'],
            ['  Kab.  Kepulauan... Seribu  ', 'kepulauan_seribu'],
            ['Kab.Bandung Barat', 'bandung_barat'],
        ];
    }

    #[DataProvider('reservedNames')]
    public function test_reserved_names_are_rejected(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new RegencyShardIdentifier)->forRegency('3308', 'KAB. '.$name);
    }

    public static function reservedNames(): array
    {
        return array_map(static fn (string $name): array => [$name], [
            'local', 'dbm', 'default', 'platform', 'mysql',
            'information_schema', 'performance_schema', 'sys',
        ]);
    }

    public function test_long_name_fits_mysql_limits_exactly(): void
    {
        $identifier = (new RegencyShardIdentifier)->forRegency('3308', 'Kabupaten '.str_repeat('a', 80));

        $this->assertSame(str_repeat('a', 52), $identifier['code']);
        $this->assertSame(64, strlen($identifier['database_name']));
    }

    #[DataProvider('unsafeDatabases')]
    public function test_raw_sql_identifiers_are_rejected(string $database): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new RegencyShardIdentifier)->assertDatabaseName($database);
    }

    public static function unsafeDatabases(): array
    {
        return [
            ['sidbm_shard_magelang`'], ['sidbm_shard_mage lang'],
            ['sidbm_shard_a;DROP_DATABASE'], ['mysql'],
            ['sidbm_shard_'.str_repeat('a', 53)],
        ];
    }

    public function test_invalid_region_code_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new RegencyShardIdentifier)->forRegency('33`8', 'Magelang');
    }

    public function test_empty_name_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new RegencyShardIdentifier)->forRegency('3308', 'KAB. ...');
    }
}
