<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Helper lingkungan sandbox untuk SQLite test (`database/*_test.sqlite`).
 *
 * Di sandbox, file test kadang terbaca "database disk image is malformed"/"readonly"
 * setelah run sebelumnya (batasan filesystem, bukan bug aplikasi). File test dibuang
 * sebelum `migrate:fresh` dijalankan — isinya memang selalu dibangun ulang oleh suite.
 * Hanya bekerja pada file SQLite bernama `*test*.sqlite` di direktori database/.
 */
final class SandboxSqliteTestDatabase
{
    /**
     * Dipanggil tepat sebelum `migrate:fresh` oleh helper test DB.
     *
     * Catatan sandbox: setelah file SQLite disentuh proses PHP yang mati di tengah run,
     * file bisa "malformed" walau integrity_check sempat OK. Karena `migrate:fresh` tetap
     * membuat ulang seluruh skema, aman menghapus file test di setiap rebuild.
     */
    public static function reset(): void
    {
        DB::purge('platform');
        DB::purge('tenant');

        foreach (self::paths() as $path) {
            if (! self::isTestSqliteFile($path)) {
                continue;
            }

            foreach (glob($path.'*') ?: [] as $file) {
                @unlink($file);
            }
        }
    }

    public static function createEmptyIfMissing(array $connections = ['platform', 'tenant']): void
    {
        // Purge koneksi yang masih memegang handle ke file lama (sudah dihapus) agar
        // SQLite tidak menulis ke inode yatim / file kosong yang baru.
        DB::purge('platform');
        DB::purge('tenant');

        foreach ($connections as $connection) {
            $path = self::pathFor($connection);
            if (! self::isTestSqliteFile($path) || ! is_dir(dirname($path))) {
                continue;
            }
            if (! file_exists($path)) {
                touch($path);
            }
        }
    }

    private static function paths(): array
    {
        return [self::pathFor('platform'), self::pathFor('tenant')];
    }

    private static function pathFor(string $connection): string
    {
        return (string) config("database.connections.{$connection}.database");
    }

    private static function isTestSqliteFile(string $path): bool
    {
        if ($path === '' || $path === ':memory:' || ! str_ends_with($path, '.sqlite')) {
            return false;
        }

        return str_contains(basename($path), 'test') && is_dir(dirname($path));
    }
}
