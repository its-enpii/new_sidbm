@extends('reports.pdf.layout')

@section('content')
    @php
        $legalName = $identity['legal_name'] ?? config('app.name');
        $districtName = $identity['district_name'] ?? '';
        $context = $ba_migrasi ?? [];
        $inventoryClasses = $context['inventory_classification'] ?? [];
        $date = \Carbon\CarbonImmutable::parse($context['effective_date'] ?? now())->locale('id');
        $dayNames = [
            1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis',
            5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu',
        ];
        $dayLabel = $dayNames[(int) $date->format('N')] ?? '';
        $day = (int) $date->format('d');
        $monthName = $date->locale('id')->translatedFormat('F');
        $yearNumber = (int) $date->format('Y');
    @endphp

    <table border="0" width="100%" cellspacing="0" cellpadding="0">
        <tr>
            <td colspan="3" align="center">
                <div style="font-size: 18px;">
                    <b>BERITA ACARA</b>
                </div>
                <div style="font-size: 16px; text-transform: uppercase;">
                    <b>PERUBAHAN FORMAT PELAPORAN DAN MIGRASI DATA KEUANGAN</b>
                </div>
                <div style="font-size: 16px; text-transform: uppercase;">
                    <b>{{ strtoupper($legalName) }}</b>
                </div>
                <div style="font-size: 12px;">
                    Nomor : ................................................
                </div>
            </td>
        </tr>
        <tr>
            <td colspan="3" height="5"></td>
        </tr>
    </table>

    <p style="text-align: justify;">
        Mendasar kepada {{ $context['regulation'] ?? 'Keputusan Menteri Desa, Pembangunan Daerah Tertinggal, dan Transmigrasi Republik Indonesia Nomor 136 Tahun 2022' }}
        maka pada hari ini {{ $dayLabel }} tanggal {{ $day }} bulan {{ $monthName }} tahun {{ $yearNumber }}
        telah dilakukan migrasi data keuangan {{ $legalName }} dari format pelaporan dan tata cara penyajian
        menggunakan pola dan tata cara mendasar pada Format pelaporan eks PNPM Mandiri Perdesaan ke dalam dan
        menggunakan format dan tata cara penyajian laporan keuangan berdasar Kepmendesa PDTT Nomor 136 Tahun 2022.
    </p>
    <p style="text-align: justify; margin-bottom: 0;">
        Berkaitan dengan proses migrasi tersebut di atas telah dilakukan penyesuaian data keuangan menggunakan
        kaidah reklasifikasi dan revaluasi aset sesuai aturan ketentuan dalam Kepmendesa PDTT Nomor 136 Tahun 2022
        dengan rincian penyesuaian sebagai berikut:
    </p>

    <ol>
        <li>
            Dilakukan pemisahan, penggantian nama akun (reklasifikasi) dan koreksi beban penyusutan (revaluasi aset)
            berdasarkan norma penyusutan terkait dengan akun Biaya dibayar dimuka, Inventaris dan aktiva tetap, dengan
            rincian sebagai berikut:
            <ul style="list-style: lower-alpha;">
                <li>
                    Nama Akun dan penggolongan/kategori serta dengan umur ekonomis menjadi:
                    <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 12px;">
                        @foreach ($inventoryClasses as $val)
                            <tr>
                                <td width="7%" align="right">{{ $loop->iteration }})</td>
                                <td>{{ $val }}</td>
                            </tr>
                        @endforeach
                    </table>
                </li>
                <li>
                    Total Perolehan Aset Tetap dan Aset tidak berwujud sesuai dengan harga awal perolehan / diakui
                    sebagai aset UPK sebelum bertransformasi menjadi BUMDesma LKD.
                </li>
                <li>
                    Dalam hal reklasifikasi dan revaluasi aset tetap dan inventaris serta aset tak berwujud
                    menghasilkan saldo perolehan dan akumulasi penyusutan yang berbeda dari pola hitung lama
                    (menggunakan kaidah penyajian laporan eks PNPM Mandiri Perdesaan) maka perbedaan nilai tersebut akan
                    berpengaruh menambah atau mengurangi saldo laba ditahan dan selanjutnya ke total aset.
                </li>
            </ul>
        </li>
        <li>
            Memisahkan nominal Cadangan Resiko Pinjaman dari Surplus ditahan dan/atau memperhitungkan ulang nilai
            resiko berdasarkan kolektibilitas dengan rincian sebagai berikut:
            <ul style="list-style: lower-alpha;">
                <li>
                    Cadangan Resiko dilakukan reklasifikasi aset sehingga penyajiannya dicatatkan/diakui sebagai
                    beban penyisihan kerugian piutang dalam akun <b>Cadangan Kerugian Piutang (CKP)</b> yang harus
                    <b>dipindahkan</b> penyajiannya dari posisi/kategori utang cadangan resiko atau surplus ditahan
                    ke dalam <b>kategori Aset dengan saldo minus (-).</b>
                </li>
                <li>
                    Berkaitan dengan poin 2.c sesuai kaidah/sistem akuntansi berbasis akrual yang diterapkan dalam
                    Kepmendesa PDTT Nomor 136 Tahun 2022, Cadangan Kerugian Piutang (CKP) diakui sebagai transaksi beban
                    penyisihan kerugian piutang saat nominal itu diungkapkan sesuai parameter dan kriteria
                    perhitungannya.
                </li>
                <li>
                    Dalam hal reklasifikasi dan revaluasi cadangan kerugian piutang (CKP) menghasilkan saldo yang
                    berbeda dari pola hitung lama (menggunakan kaidah penyajian laporan eks PNPM Mandiri Perdesaan) maka
                    perbedaan nilai tersebut akan berpengaruh menambah atau mengurangi laba ditahan dan total aset.
                </li>
            </ul>
        </li>
        <li>
            Terlampir Laporan Posisi Keuangan hasil migrasi data ke dalam format pelaporan sesuai Kepmendesa PDTT
            Nomor 136 Tahun 2022 dan Laporan Posisi Keuangan (Neraca) dan pendukungnya sesuai format pelaporan eks
            PNPM Mandiri Perdesaan {{ $legalName }} per tanggal {{ $date_formatted }}
            sebagai bagian yang tak terpisahkan dari Berita Acara ini.
        </li>
        <li>
            Penyesuaian dan migrasi data keuangan ini telah dibahas dan disepakati dalam Musyawarah Antar Desa
            Tahunan/Khusus pada hari {{ $dayLabel }} tanggal {{ $day }} bulan {{ $monthName }} tahun
            {{ $yearNumber }} dan untuk menjadi pedoman dalam pencatatan, penatausahaan dan penyajian laporan serta
            pemeriksaan laporan {{ $legalName }} sampai dengan diterbitkannya regulasi baru yang mengikat penyajian
            laporan keuangan BUMDesma LKD secara nasional.
        </li>
    </ol>
    <p>
        Demikian Berita Acara ini dibuat dengan sebenar-benarnya untuk dapat digunakan sebagaimana mestinya.
    </p>

    <table border="0" width="100%" cellspacing="0" cellpadding="0">
        <tr>
            <td colspan="3" height="20">&nbsp;</td>
        </tr>
        <tr>
            <td width="60%">&nbsp;</td>
            <td width="10%">Dibuat di</td>
            <td width="30%">: {{ $districtName }}</td>
        </tr>
        <tr>
            <td width="60%">&nbsp;</td>
            <td width="10%">Tanggal</td>
            <td width="30%">: {{ $date_formatted }}</td>
        </tr>
    </table>

    <table border="0" width="100%" cellspacing="0" cellpadding="0">
        <tr>
            <td colspan="2">&nbsp;</td>
        </tr>
        <tr>
            <td align="center" width="50%">Direktur Utama</td>
            <td align="center" width="50%">Bendahara</td>
        </tr>
        <tr>
            <td colspan="2" height="50">&nbsp;</td>
        </tr>
        <tr>
            <td align="center">( {{ $identity['director_name'] ?? '........................' }} )</td>
            <td align="center">(..............................)</td>
        </tr>

        <tr>
            <td colspan="2" height="20">&nbsp;</td>
        </tr>
        <tr>
            <td align="center" colspan="2">Mengetahui:</td>
        </tr>
        <tr>
            <td align="center">Badan Pengawas</td>
            <td align="center">Badan Kerja Antar Desa</td>
        </tr>
        <tr>
            <td colspan="2" height="50">&nbsp;</td>
        </tr>
        <tr>
            <td align="center">( {{ $identity['supervisor_name'] ?? '..............................' }} )</td>
            <td align="center">(..............................)</td>
        </tr>
    </table>
@endsection
