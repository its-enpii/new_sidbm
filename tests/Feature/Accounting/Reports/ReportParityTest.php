<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting\Reports;

use App\Domain\Accounting\Services\Reports\DocumentFormat;
use App\Domain\Accounting\Services\Reports\DocumentKindClassifier;
use App\Domain\Reports\Services\ReportSignatureService;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Paritas format dokumen SIDBM vs legacy (audit dokumen laporan).
 *
 * Dokumen (surat/perjanjian/laporan) wajib mempertahankan format & frasa legacy persis.
 * Larangan "Unit Usaha"/penamaan UI lain hanya berlaku untuk UI aplikasi, BUKAN isi dokumen.
 *
 * Catatan: test ini bekerja pada level sumber Blade (tanpa tenant DB) agar stabil dan
 * dapat dijalankan cepat; render penuh diverifikasi oleh test laporan domain terkait.
 */
final class ReportParityTest extends TestCase
{
    private const KIND_NEEDLE_TERIMA = 'Terima Dari';

    private const KIND_NEEDLE_BAYAR = 'Dibayar Kepada';

    private function bladeContents(string $relative): string
    {
        $path = resource_path('views/'.$relative);
        self::assertFileExists($path, "Blade {$relative} must exist.");

        return (string) file_get_contents($path);
    }

    public function test_calk_keeps_legacy_narrative_phrases(): void
    {
        $blade = $this->bladeContents('reports/pdf/calk.blade.php');

        // Frasa baku dokumen legacy — tidak boleh diubah walau ada larangan penamaan UI.
        self::assertStringContainsString('didirikan dengan kegiatan Usaha Utama DBM', $blade);
        self::assertStringContainsString('CATATAN ATAS LAPORAN KEUANGAN', $blade);
        self::assertStringContainsString('Gambaran Umum', $blade);
        self::assertStringContainsString('Ikhtisar Kebijakan Akutansi', $blade);
        self::assertStringContainsString('Informasi Tambahan Laporan Keuangan', $blade);
        self::assertStringContainsString('kegiatan usaha Dana Bergulir Masyarakat (DBM)', $blade);
    }

    public function test_penilaian_kesehatan_blade_matches_legacy_six_column_grid(): void
    {
        $blade = $this->bladeContents('reports/pdf/penilaian_kesehatan.blade.php');

        // Ringkasan Predikat box must be gone (not part of legacy SIMAK).
        self::assertStringNotContainsString('Ringkasan Predikat', $blade);

        // Four-bracket classification header + legacy 6-column layout.
        self::assertStringContainsString('Klasifikasi Tingkat Kesehatan', $blade);
        self::assertStringContainsString('>Sehat</th>', $blade);
        self::assertStringContainsString('>Cukup Sehat</th>', $blade);
        self::assertStringContainsString('>Kurang Sehat</th>', $blade);
        self::assertStringContainsString('>Tidak Sehat</th>', $blade);
        self::assertStringContainsString('>Rasio</th>', $blade);
        self::assertStringContainsString('>Parameter</th>', $blade);
        self::assertStringContainsString('>Skor</th>', $blade);
        self::assertStringContainsString('>Status</th>', $blade);

        // Cumulative score footer rows identical to legacy thresholds.
        self::assertMatchesRegularExpression('/(>|&gt;)\s*87\.5 - 100/', $blade);
        self::assertMatchesRegularExpression('/(>|&gt;)\s*62\.5 - 87\.5/', $blade);
        self::assertMatchesRegularExpression('/(>|&gt;)\s*37\.5 - 62\.5/', $blade);
        self::assertMatchesRegularExpression('/(<|&lt;)=\s*37\.5/', $blade);
        self::assertStringContainsString('Komulatif skor dalam parameter Bumdesma dengan usaha utama DBM', $blade);
    }

    public function test_intangible_assets_blade_uses_intangible_title(): void
    {
        $blade = $this->bladeContents('reports/pdf/assets/intangible_assets.blade.php');

        self::assertStringNotContainsString('ASET TETAP', $blade);
        self::assertStringContainsString('DAFTAR REKAPITULASI INVENTARIS / ASET TAK BERWUJUD', $blade);
        self::assertStringContainsString('Amortisasi', $blade);
    }

    public function test_fixed_assets_blade_keeps_legacy_column_labels(): void
    {
        $blade = $this->bladeContents('reports/pdf/assets/fixed_assets.blade.php');

        self::assertStringContainsString('DAFTAR REKAPITULASI INVENTARIS / ASET TETAP', $blade);
        self::assertStringContainsString('Umur Eko.', $blade);
        self::assertStringContainsString('Satuan Susut', $blade);
    }

    public function test_asset_blades_use_legacy_id_column_label(): void
    {
        foreach (['fixed_assets', 'intangible_assets'] as $file) {
            $blade = $this->bladeContents("reports/pdf/assets/{$file}.blade.php");
            self::assertStringContainsString('>Id</th>', $blade, "{$file} must use legacy 'Id' header.");
            self::assertStringContainsString('Umur Eko.', $blade);
            self::assertStringNotContainsString('Kode/ID', $blade);
            self::assertStringNotContainsString('Umur (Bln)', $blade);
        }
    }

    public function test_ba_migrasi_blade_carries_kepmendesa_136_narrative(): void
    {
        $blade = $this->bladeContents('reports/pdf/annual/ba_migrasi.blade.php');

        self::assertStringContainsString('PERUBAHAN FORMAT PELAPORAN DAN MIGRASI DATA KEUANGAN', $blade);
        // Frasa legacy memakai huruf kecil pada "tahun" (ikon deskripsi dokumen BA migrasi).
        self::assertMatchesRegularExpression('/Nomor 136 tahun 2022/i', $blade);
        self::assertStringContainsString('Kepmendesa PDTT Nomor 136 Tahun 2022', $blade);
        self::assertStringContainsString('reklasifikasi', $blade);
        self::assertStringContainsString('revaluasi', $blade);
        self::assertStringContainsString('Cadangan Kerugian Piutang', $blade);
    }

    public function test_trial_balance_title_matches_legacy_lajur_identity(): void
    {
        $blade = $this->bladeContents('reports/pdf/trial_balance.blade.php');

        // Neraca Saldo lajur: kolom Neraca Saldo | Laba Rugi | Neraca, bukan Neraca posisi.
        self::assertStringContainsString('<b>NERACA SALDO</b>', $blade);
        self::assertStringContainsString("'title' => 'Neraca Saldo", $blade);
        self::assertStringContainsString('>Laba Rugi</th>', $blade);
        self::assertStringContainsString('>Neraca</th>', $blade);
        self::assertStringContainsString('Surplus/Devisit', $blade);
    }

    public function test_balance_sheet_keeps_neraca_title_and_totals(): void
    {
        $blade = $this->bladeContents('reports/pdf/balance_sheet.blade.php');

        self::assertStringContainsString('<b>NERACA</b>', $blade);
        self::assertStringContainsString('Jumlah Liabilitas + Ekuitas', $blade);
        self::assertStringContainsString("Jumlah {{ \$l1['name'] }}", $blade);
    }

    public function test_cash_evidence_wrappers_forward_document_kind_to_shared_document(): void
    {
        foreach (['bkm' => DocumentKindClassifier::KIND_BKM, 'bkk' => DocumentKindClassifier::KIND_BKK, 'bm' => DocumentKindClassifier::KIND_BM] as $file => $kind) {
            $blade = $this->bladeContents("reports/pdf/cash_evidence/{$file}.blade.php");
            self::assertStringContainsString("DocumentKindClassifier::KIND_{$kind}", $blade);
            // @include meneruskan data eksplisit — satu-satunya cara yang bekerja, karena
            // Illuminate\View\Factory tidak punya instance() (dulu 500 di seluruh cetak bukti kas).
            self::assertStringContainsString("['kind' => DocumentKindClassifier::KIND_{$kind}]", $blade);
            self::assertStringNotContainsString('view()->instance(', $blade);
        }

        $document = $this->bladeContents('reports/pdf/cash_evidence/_document.blade.php');
        self::assertStringContainsString('$kind ?? DocumentKindClassifier::KIND_BM', $document);
        self::assertStringNotContainsString("view()->shared('__cash_evidence_kind')", $document);
    }

    public function test_cash_evidence_document_falls_back_to_requested_kind(): void
    {
        // Render di dalam test membutuhkan tempnam() yang diblokir sandbox (FileSystemException),
        // sehingga perilaku include diverifikasi dari Blade terkompilasi: `$kind` diteruskan
        // wrapper lewat @include(['kind' => ...]) dan dipakai langsung oleh dokumen.
        $compiled = $this->compileBlade('reports/pdf/cash_evidence/_document');

        self::assertStringContainsString('$kind ??', $compiled);
        self::assertStringNotContainsString('view()->shared', $compiled);
        self::assertStringContainsString('isMemorial = ! $isCashIn && ! $isCashOut', $compiled);
        self::assertStringContainsString(self::KIND_NEEDLE_TERIMA, $compiled);
        self::assertStringContainsString(self::KIND_NEEDLE_BAYAR, $compiled);
    }

    private function compileBlade(string $view): string
    {
        $path = resource_path('views/'.str_replace('.', '/', $view).'.blade.php');

        return (string) app('blade.compiler')->compileString((string) file_get_contents($path));
    }

    public function test_document_layout_registration_line_matches_legacy(): void
    {
        $layout = $this->bladeContents('reports/pdf/layout.blade.php');

        self::assertStringContainsString('SK Kemenkumham RI No.', $layout);
    }

    public function test_registration_label_helps_format_legacy_copy_header(): void
    {
        $format = new DocumentFormat;

        self::assertSame('SK Kemenkumham RI No. AHU-001', $format->registrationLabel('AHU-001'));
        self::assertSame('', $format->registrationLabel(''));
        self::assertSame('', $format->registrationLabel(null));
    }

    public function test_mou_and_annual_documents_keep_legacy_titles(): void
    {
        self::assertStringContainsString(
            'NASKAH PERJANJIAN KERJASAMA ANTAR DESA',
            $this->bladeContents('reports/pdf/annual/mou.blade.php'),
        );
        self::assertStringContainsString(
            'BERITA ACARA PENGESAHAN & PERTANGGUNGJAWABAN LAPORAN KEUANGAN',
            $this->bladeContents('reports/pdf/annual/ba_pergantian.blade.php'),
        );
        self::assertStringContainsString(
            'Sampai Dengan',
            $this->bladeContents('reports/pdf/annual/surat_pengantar.blade.php'),
        );
    }

    public function test_loan_schedule_vs_actual_keeps_legacy_column_headers(): void
    {
        $blade = $this->bladeContents('reports/pdf/loan_schedule_vs_actual.blade.php');

        self::assertStringContainsString('KELOMPOK - LOAD ID', strtoupper($blade));
        self::assertStringContainsString('Nomor SPK', $blade);
        self::assertStringContainsString('Pengajuan', $blade);
        self::assertStringContainsString('Pencairan', $blade);
        self::assertStringContainsString('J U M L A H', $blade);
    }

    public function test_all_seventeen_sidbm_report_views_contain_tanda_tangan_slot(): void
    {
        $views = [
            'reports/pdf/balance_sheet.blade.php',
            'reports/pdf/income_statement.blade.php',
            'reports/pdf/cash_flow.blade.php',
            'reports/pdf/equity_change.blade.php',
            'reports/pdf/trial_balance.blade.php',
            'reports/pdf/general_ledger.blade.php',
            'reports/pdf/journal.blade.php',
            'reports/pdf/calk.blade.php',
            'reports/pdf/loan_schedule_vs_actual.blade.php',
            'reports/pdf/annual/surat_pengantar.blade.php',
            'reports/pdf/lending/cadangan_penghapusan.blade.php',
            'reports/pdf/lending/jatuh_tempo.blade.php',
            'reports/pdf/lending/kolek_desa.blade.php',
            'reports/pdf/lending/lpp_desa.blade.php',
            'reports/pdf/lending/lpp_kelompok.blade.php',
            'reports/pdf/lending/tidak_layak.blade.php',
            'reports/pdf/lending/tunggakan.blade.php',
        ];

        foreach ($views as $view) {
            $contents = $this->bladeContents($view);
            self::assertStringContainsString('tanda_tangan', $contents, "View {$view} must contain tanda_tangan slot.");
        }
    }

    public function test_report_signature_service_token_substitution_and_table_render(): void
    {
        $service = new ReportSignatureService;

        $mockTemplate = '<table style="width:100%" border="0" onclick="alert(1)">'
            .'<tr>'
            .'<td style="text-align:center">Diperiksa Oleh: <b>{kades}</b> ({sebutan_kades})</td>'
            .'<td style="text-align:center">Dilaporkan Oleh: <b>{ketua}</b> ({nama_kelompok})</td>'
            .'<td style="text-align:center">Disetujui Oleh: <b>{kepala_lembaga}</b> ({nama_kec})</td>'
            .'</tr>'
            .'<tr><td colspan="3">{tanggal} | {pengawas}</td></tr>'
            .'</table>';

        $sigHtml = $service->html('laporan_keuangan', [
            'template_html' => $mockTemplate,
            'tanggal' => '2026-10-12',
            'desa' => 'Pulokulon',
            'kades' => 'Sisilia Trisnowati',
            'sebutan_kades' => 'Kepala Desa',
            'nama_kelompok' => 'Mawar Indah',
            'ketua' => 'Aji Sulistyowati Kusuma',
            'nama_kec' => 'Kecamatan Pulokulon',
            'kepala_lembaga' => 'Bambang Tri Wahyono',
        ]);

        // Table and style preserved, onclick handler stripped
        self::assertStringContainsString('<table style="width:100%"', $sigHtml);
        self::assertStringNotContainsString('onclick', $sigHtml);

        // Substituted tokens
        self::assertStringContainsString('Sisilia Trisnowati', $sigHtml);
        self::assertStringContainsString('Kepala Desa', $sigHtml);
        self::assertStringContainsString('Mawar Indah', $sigHtml);
        self::assertStringContainsString('Aji Sulistyowati Kusuma', $sigHtml);
        self::assertStringContainsString('Bambang Tri Wahyono', $sigHtml);
        self::assertStringContainsString('Kecamatan Pulokulon', $sigHtml);
        self::assertStringContainsString('12 Oktober 2026', $sigHtml);

        // Token without value remains literal placeholder
        self::assertStringContainsString('{pengawas}', $sigHtml);

        // Render via Blade
        $rendered = Blade::render('{!! $tanda_tangan !!}', ['tanda_tangan' => $sigHtml]);
        self::assertStringContainsString('<table', $rendered);
        self::assertStringContainsString('Bambang Tri Wahyono', $rendered);
        self::assertStringContainsString('12 Oktober 2026', $rendered);
    }
}
