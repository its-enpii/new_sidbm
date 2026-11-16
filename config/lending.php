<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Pengaturan Premi Asuransi Pemanfaat
    |--------------------------------------------------------------------------
    |
    | Tabel district modern belum menyimpan `besar_premi` / `pengaturan_asuransi`
    | (legacy: tabel kecamatan). Nilai sementara diambil dari config/env ini.
    | Nilai sumber (per koperasi/kecamatan) masih menunggu keputusan owner.
    |
    | insurance_mode: 1 = premi = pokok x rate; 2 = premi = (pokok + jasa) x rate.
    |
    */

    'insurance_premium_rate' => (float) env('LENDING_INSURANCE_PREMIUM_RATE', 0),

    'insurance_mode' => (int) env('LENDING_INSURANCE_MODE', 1),

    /*
    |--------------------------------------------------------------------------
    | Denda Surat Tagihan
    |--------------------------------------------------------------------------
    |
    | Persen denda yang ditagihkan pada Surat Tagihan (dokumen `tagihan`),
    | dihitung dari total tunggakan (pokok + jasa) berjalan.
    | Permintaan DBM Kec. Manisrenggo: 5%.
    |
    */

    'billing_penalty_rate' => (float) env('LENDING_BILLING_PENALTY_RATE', 0.05),

    /*
    |--------------------------------------------------------------------------
    | Pernyataan Tanggung Renteng — Setting Per Kecamatan
    |--------------------------------------------------------------------------
    |
    | Legacy (tabel kecamatan) menyimpan `tanggung_renteng` (klausul <li> kustom)
    | dan melewati blok "Mengetahui" untuk lokasi 188. Skema modern belum punya
    | penyimpanan per kecamatan; nilai sementara diambil dari config ini.
    | Sumber per-district masih menunggu keputusan owner (pola DOK-6 premi).
    |
    | tanggung_renteng_custom_clauses: daftar teks klausul, dirender sebagai <li>.
    | skip_knowing_block: true = sembunyikan blok ttd "Mengetahui," (padanan lokasi 188).
    |
    */

    'tanggung_renteng_custom_clauses' => [],

    'skip_knowing_block' => (bool) env('LENDING_SKIP_KNOWING_BLOCK', false),

];
