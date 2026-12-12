<?php

declare(strict_types=1);

namespace Tests\Feature\Regency;

use Tests\TestCase;

/**
 * Catatan #10: kata "UPK" bukan bagian identitas aplikasi ini.
 * Kop laporan kecamatan wajib memakai label sistem sendiri.
 *
 * Tes ini merender layout nyata (bukan membaca string sumber) lalu
 * meng-assert isi HTML yang benar-benar dikirim ke dompdf.
 */
class RegencyLetterheadTest extends TestCase
{
    private function renderLetterhead(): string
    {
        return view('reports.pdf.regency.layout', [
            'title' => 'Laporan Konsolidasi',
            'logo_url' => null,
            'regency_name' => 'Cilacap',
            'official_name' => 'Badan Pengelola Keuangan Kecamatan',
            'regency_address' => 'Jl. Raya Cilacap No. 1',
        ])->render();
    }

    public function test_letterhead_does_not_carry_upk_label(): void
    {
        $html = $this->renderLetterhead();

        $this->assertStringNotContainsString('UPK', $html);
        $this->assertStringNotContainsString('upk', $html);
    }

    public function test_letterhead_keeps_institutional_identity(): void
    {
        $html = $this->renderLetterhead();

        $this->assertStringContainsString('PEMERINTAH KABUPATEN CILACAP', $html);
        $this->assertStringContainsString('SISTEM INFORMASI KEUANGAN GABUNGAN KECAMATAN', $html);
        $this->assertStringContainsString('BADAN PENGELOLA KEUANGAN KECAMATAN', $html, 'official_name tampil uppercase pada kop');
    }
}
