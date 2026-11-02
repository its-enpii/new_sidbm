<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seed 5 aplikasi kontrol-plane ke tabel `applications` (connection: platform).
 *
 * Baris ini adalah sumber kebenaran yang dipakai seluruh platform:
 *   - holding=2, sidbm=3, akubumdes=4, admin=7, website=9 (di `company_platform`)
 *   - `SubscriptionGateService` me-resolve `applications.id` lewat `slug`.
 *
 * IDEMPOTEN: memakai `updateOrInsert(['slug' => ...])`, jadi aman dijalankan
 * berulang dan TIDAK menimpa/menduplikasi baris yang sudah ada di
 * `company_platform`. ID tidak di-hardcode sebagai nilai paksa; kolom `id` di
 * DB nyata memang eksplisit, tetapi seeder ini membiarkan MySQL/SQLite
 * menetapkannya (baris yang sudah ada dipertahankan apa adanya).
 */
final class ApplicationSeeder extends Seeder
{
    /**
     * Definisi 5 aplikasi (urutan = urutan kemunculan di DB nyata).
     *
     * `deployment_key` sengaja relatif terhadap `base_url` (lihat kolom
     * `deployment_key` di DB nyata); hanya diisi bila kodenya bermakna.
     *
     * @var list<array{slug: string, name: string, base_url: string, description: string|null, has_financial_report: bool}>
     */
    private const APPLICATIONS = [
        [
            'slug' => 'holding',
            'name' => 'Enpii Holding',
            'base_url' => 'http://127.0.0.1:8202',
            'description' => 'Portal konsolidasi holding',
            'has_financial_report' => true,
        ],
        [
            'slug' => 'sidbm',
            'name' => 'SIDBM',
            'base_url' => 'http://127.0.0.1:8203',
            'description' => null,
            'has_financial_report' => true,
        ],
        [
            'slug' => 'akubumdes',
            'name' => 'Akubumdes',
            'base_url' => 'http://127.0.0.1:8204',
            'description' => null,
            'has_financial_report' => true,
        ],
        [
            'slug' => 'admin',
            'name' => 'Enpii Admin',
            'base_url' => 'http://127.0.0.1:8201/admin',
            'description' => 'Panel superadmin platform',
            'has_financial_report' => false,
        ],
        [
            'slug' => 'website',
            'name' => 'Website Builder',
            'base_url' => 'http://127.0.0.1:8205',
            'description' => 'Website builder & public site',
            'has_financial_report' => false,
        ],
    ];

    public function run(): void
    {
        // `applications` adalah tabel control-plane di connection platform.
        $connection = DB::connection((string) config('tenancy.platform_connection', 'platform'));

        // Lingkungan tanpa tabel (subset skema) -> seeder tidak melakukan apa-apa.
        if (! Schema::connection($connection->getName())->hasTable('applications')) {
            $this->command?->warn('ApplicationSeeder: tabel `applications` tidak ditemukan; seeder dilewati.');

            return;
        }

        foreach (self::APPLICATIONS as $definition) {
            $connection->table('applications')->updateOrInsert(
                ['slug' => $definition['slug']],
                [
                    'name' => $definition['name'],
                    'base_url' => $definition['base_url'],
                    'description' => $definition['description'],
                    'has_financial_report' => (bool) $definition['has_financial_report'],
                    'is_active' => true,
                    'updated_at' => now(),
                    // Hanya diisi saat insert; baris lama tidak diubah nilainya.
                    'created_at' => now(),
                ],
            );
        }

        $this->command?->info(sprintf(
            'ApplicationSeeder: %d aplikasi disiapkan (holding, sidbm, akubumdes, admin, website).',
            count(self::APPLICATIONS),
        ));
    }
}
