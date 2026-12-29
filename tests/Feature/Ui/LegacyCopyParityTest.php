<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use PHPUnit\Framework\TestCase;

final class LegacyCopyParityTest extends TestCase
{
    private const ROOT = __DIR__.'/../../..';

    public function test_core_ui_preserves_domain_terms_with_adapted_wording(): void
    {
        $journalFields = [
            'Tanggal Transaksi',
            'Pilih jenis transaksi',
            "'Pilih ' + sumberDanaLabel.toLowerCase()",
            "'Pilih ' + disimpanKeLabel.toLowerCase()",
            'label="Nominal"',
            'Jumlah Unit',
        ];

        $expected = [
            'resources/js/Layouts/AuthenticatedLayout.vue' => [
                'Register Penduduk',
                'Daftar Penduduk',
                'Register Kelompok',
                'Register Lembaga',
                'Registrasi Pinjaman',
                'Tahapan Perguliran',
                'Input Jurnal Umum',
                'Jurnal Angsuran',
                'E-Budgeting',
                'Chart of Account (CoA)',
                'Daftar Invoice',
                'SI DBM',
            ],
            'resources/js/Pages/Accounting/JournalEntries/Create.vue' => [
                ...$journalFields,
                'Simpan Transaksi',
            ],
            'resources/js/Pages/Accounting/JournalEntries/Edit.vue' => $journalFields,
            'resources/js/Pages/Accounting/JournalEntries/Installment.vue' => [
                'Jurnal Angsuran',
                'Catat pembayaran angsuran pinjaman',
                'Tanggal Transaksi',
                'Total Bayar',
                'Tujuan',
                'Posting',
                'Angsuran Anggota',
            ],
            'resources/js/Pages/Accounting/Journals/Index.vue' => [
                'Jurnal Umum',
                'Cetak Bukti Transaksi',
                'Reversal di bawah',
                'senilai Rp -',
                'Data tidak ditemukan',
            ],
            'resources/js/Pages/Accounting/PeriodClose/Index.vue' => [
                '1. Tutup Buku',
                'Simpan Alokasi Laba',
                'Tahun Buku',
            ],
            'resources/js/Pages/Budgeting/Index.vue' => [
                'E-Budgeting',
                'Simpan Rencana Anggaran',
            ],
            'resources/js/Pages/Accounting/Reports/Index.vue' => [
                'Pelaporan',
                'Preview',
            ],
            'resources/js/Pages/Settings/Index.vue' => [
                'Personalisasi SOP',
                'Tanda Tangan Pelaporan',
            ],
            'resources/js/Pages/Lending/Loans/Index.vue' => [
                'Proposal (P)',
                'Waiting (W)',
                'Hapus Proposal',
            ],
            'resources/js/Pages/Lending/Loans/Show.vue' => [
                'Kembalikan ke Proposal?',
            ],
            'resources/js/Pages/MasterData/Members/Index.vue' => [
                'Register Penduduk',
                'Nama Lengkap',
            ],
            'resources/js/Pages/MasterData/Villages/Index.vue' => [
                'Data Desa',
            ],
            'resources/js/composables/useConfirm.js' => [
                'Peringatan',
            ],
            'app/Http/Controllers/Accounting/JournalEntryController.php' => [
                'berhasil disimpan',
            ],
            'app/Domain/Accounting/Services/JournalEntryOptionResolver.php' => [
                'Penyisihan Piutang (CKP)',
                'Penghapusan ATI',
            ],
        ];

        foreach ($expected as $relativePath => $strings) {
            $contents = $this->readSource($relativePath);

            foreach ($strings as $string) {
                self::assertStringContainsString($string, $contents, $relativePath);
            }
        }
    }

    public function test_legacy_paraphrases_are_not_used_in_mapped_ui_pages(): void
    {
        $oldFields = ['Tgl Transaksi', '-- Pilih', "'-- ' +", 'Nominal Rp.', 'Jml. Unit'];
        $removedParaphrases = [
            'resources/js/Pages/Accounting/JournalEntries/Create.vue' => $oldFields,
            'resources/js/Pages/Accounting/JournalEntries/Edit.vue' => $oldFields,
            'resources/js/Pages/Budgeting/Index.vue' => ['E - Budgeting'],
            'resources/js/Pages/Lending/Loans/Show.vue' => ['Kembalikan Ke Proposal'],
            'resources/js/Pages/Dashboard.vue' => [
                'disini', 'meminimalisir', 'Whatsapp', 'Tgl Jatuh Tempo', 'No Pinjaman', 'Pembayaran Hutang',
            ],
            'resources/js/Layouts/AuthenticatedLayout.vue' => [
                'E - Budgeting', 'Chart Of Account', 'Bumdesma Lkd', 'Logout?', 'aria-label="Logout"',
                'Tambah Anggota',
                'Daftar Anggota',
                'Catat Jurnal Angsuran',
                'Daftar Jurnal',
                'Daftar Pos Akun (COA)',
                'Lembaga Lain',
            ],
            'resources/js/Pages/Accounting/JournalEntries/Installment.vue' => [
                'Catat Jurnal Angsuran',
                'Rincian Per Anggota',
            ],
            'resources/js/Pages/Accounting/Journals/Index.vue' => [
                'Reversal dibawah',
                'Daftar Jurnal',
            ],
            'resources/js/Pages/Accounting/PeriodClose/Index.vue' => [
                'Bagi Hasil Laba',
            ],
            'resources/js/Pages/Lending/Loans/Index.vue' => [
                'Menunggu Cair',
            ],
            'resources/js/Pages/MasterData/Members/Index.vue' => [
                'Tambah Anggota',
                'Daftar Anggota',
            ],
            'resources/js/Pages/MasterData/Institutions/Index.vue' => [
                'Lembaga Lain',
            ],
        ];

        foreach ($removedParaphrases as $relativePath => $strings) {
            $contents = $this->readSource($relativePath);

            foreach ($strings as $string) {
                self::assertStringNotContainsString($string, $contents, $relativePath);
            }
        }
    }

    private function readSource(string $relativePath): string
    {
        $path = self::ROOT.'/'.$relativePath;

        self::assertFileExists($path);

        $contents = file_get_contents($path);

        self::assertIsString($contents, $relativePath);

        return $contents;
    }
}
