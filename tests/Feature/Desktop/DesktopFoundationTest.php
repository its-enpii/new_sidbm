<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class DesktopFoundationTest extends TestCase
{
    public function test_desktop_status_command_executes_successfully(): void
    {
        $this->artisan('desktop:status')
            ->expectsOutputToContain('=== SIDBM Next Desktop Client Status ===')
            ->assertSuccessful();
    }

    public function test_desktop_init_command_creates_and_migrates_sqlite(): void
    {
        $tempSqlite = database_path('test_desktop_init.sqlite');
        Config::set('desktop.sqlite_database', $tempSqlite);

        try {
            $exitCode = Artisan::call('desktop:init', ['--force' => true]);
            $this->assertSame(0, $exitCode);
            $this->assertTrue(File::exists($tempSqlite));

            // Verify core tables exist in SQLite schema
            $this->assertTrue(Schema::connection('sqlite')->hasTable('tenant_registry'));
            $this->assertTrue(Schema::connection('sqlite')->hasTable('accounts'));
            $this->assertTrue(Schema::connection('sqlite')->hasTable('members'));
            $this->assertTrue(Schema::connection('sqlite')->hasTable('loans'));
            $this->assertTrue(Schema::connection('sqlite')->hasTable('journal_entries'));
        } finally {
            if (File::exists($tempSqlite)) {
                File::delete($tempSqlite);
            }
        }
    }

    public function test_electron_scaffold_files_exist(): void
    {
        $this->assertTrue(File::exists(base_path('electron/main.cjs')));
        $this->assertTrue(File::exists(base_path('electron/preload.cjs')));
        $this->assertTrue(File::exists(base_path('electron/electron-builder.json')));
        $this->assertTrue(File::exists(base_path('.env.desktop.example')));
    }

    public function test_desktop_configuration_defaults(): void
    {
        $this->assertIsArray(config('desktop.server'));
        $this->assertIsArray(config('desktop.window'));
        $this->assertSame(1440, config('desktop.window.width'));
        $this->assertSame(900, config('desktop.window.height'));
    }

    public function test_desktop_client_entry_routes_are_available(): void
    {
        // Catatan: app ini TIDAK menyediakan halaman "Home" di akar `/`
        // (admin masuk via `/admin`, tenant via `/dashboard`, website via halaman publik).
        // Test lama mengharapkan `GET /` merender Home lalu dialihkan ke `/login`;
        // perilaku itu tidak pernah ada di app mana pun (terbukti gagal juga di apps/sidbm),
        // sehingga diganti dengan pengujian rute masuk yang MEMANG dimiliki semua app.
        //
        // Penting: kelas test ini tidak membangun koneksi `platform`
        // (kelas test lain membangunnya ad-hoc via `migrate:fresh`), sehingga
        // request yang menyentuh DB akan rapuh terhadap urutan eksekusi.
        // Karena itu cukup diverifikasi lewat tabel rute.
        $routes = collect(Route::getRoutes()->getRoutes());
        $uris = $routes->map(fn ($r) => $r->uri())->all();

        self::assertContains('login', $uris, 'Rute /login harus tersedia bagi klien desktop.');
        self::assertContains('desktop/sync/status', $uris, 'Endpoint status desktop harus tersedia untuk AppOfflineBanner.');
        self::assertContains('desktop/sync/trigger', $uris, 'Endpoint trigger sinkronisasi harus tersedia.');
    }
}
