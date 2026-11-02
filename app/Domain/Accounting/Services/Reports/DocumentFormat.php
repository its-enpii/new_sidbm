<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Services\Reports;

/**
 * Format teks dokumen cetak (kop surat, footer) yang disalin dari legacy SIDBM.
 *
 * Dipisah dari Blade agar dapat diuji langsung dan dipakai konsisten oleh layout
 * laporan (reports/pdf/layout.blade.php) maupun dokumen lain (CALK, penilaian, dll).
 */
final class DocumentFormat
{
    /**
     * Baris nomor badan hukum pada kop surat. Legacy selalu mencetak awalan
     * "SK Kemenkumham RI No." diikuti nomor registrasi; bila nomor kosong, seluruh
     * baris dikosongkan (tidak mencetak label tanpa nomor).
     */
    public function registrationLabel(?string $registration): string
    {
        $registration = trim((string) $registration);

        return $registration === '' ? '' : 'SK Kemenkumham RI No. '.$registration;
    }
}
