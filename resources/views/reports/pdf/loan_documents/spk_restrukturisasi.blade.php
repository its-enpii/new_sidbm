@php
    use App\Support\IndonesianDate;
    use App\Support\IndonesianNumber;

    $committeeChair = $tokens['{nama_ketua}'] ?? '';
    $committeeSecretary = $tokens['{nama_sekretaris}'] ?? '';
    $committeeTreasurer = $tokens['{nama_bendahara}'] ?? '';
    $signatureHtml = $signature ?? '';
    $legalName = $identity['legal_name'] ?? '';
    $shortName = ($identity['short_name'] ?? '') !== '' ? $identity['short_name'] : $legalName;
    $districtName = $identity['district_name'] ?? '';
    $regencyName = $identity['regency_name'] ?? '';
    $tglCair = $loan['disbursed_at'] ?? '';
    $tglCairLabel = $tglCair ? IndonesianDate::latin($tglCair) : '';
    $hariCair = $tglCair ? IndonesianDate::dayName($tglCair) : '';
    $spkNo = $loan['loan_number'] ?? '';

    $jangka = (int) ($loan['term_months'] ?? 0);
    $alokasi = (int) ($loan['principal_amount'] ?? 0);
    $prosJasa = (float) ($loan['interest_rate'] ?? 0);
    $jasaPerPeriode = $prosJasa > 0 && $jangka > 0 ? number_format($prosJasa / $jangka, 2) : '0';

    $satuanJangka = \Illuminate\Support\Str::contains((string) ($loan['principal_frequency'] ?? ''), 'week') ? 'minggu' : 'bulan';
    $lokasiKelompok = trim(($group['address'] ?? '') . ', ' . ($group['village'] ?? '') . ' ' . $districtName . ' ' . $regencyName) . '.';
    $reschedule = $reschedule ?? ['has_history' => false, 'rescheduled_at_label' => ''];
@endphp

<style>
    * {
        font-family: Arial, Helvetica, sans-serif;
    }

    html {
        margin: 75.59px;
        margin-left: 94.48px;
    }

    table tr th,
    table tr td {
        padding: 2px 4px;
    }
</style>

<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 14px;">
    <tr>
        <td colspan="3" align="center">
            <div style="font-size: 18px;">
                <b><u>SURAT PERJANJIAN PINJAMAN RESTRUKTURISASI</u></b>
            </div>
            <div style="font-size: 14px;">
                No : {{ $spkNo }}
            </div>
        </td>
    </tr>
    <tr>
        <td colspan="3" height="10"></td>
    </tr>
</table>

<div style="text-align: justify; font-size: 14px;">
    Sesuai Surat Perjanjian Pinjaman Dana Bergulir Masyarakat {{ $shortName }},
    Kec. {{ $districtName }} Kab. {{ $regencyName }},
    No: {{ $spkNo }}
</div>

<div style="text-align: justify; font-size: 14px; margin-top: 5px;">
    Tanggal; {{ $tglCairLabel }}
</div>

<div style="text-align: justify; font-size: 14px; margin-top: 5px;">
    Yang selanjutnya dipertegas melalui dokumen Penyelesaian Pinjaman Bermasalah,
    yang disetujui dan disepakati oleh seluruh pemanfaat serta diketahui
    dan telah dibubuhi tandatangan serta cap/meterai yang cukup.
</div>

<div style="text-align: justify; font-size: 14px; margin-top: 5px;">
    Maka, Berdasarkan Surat Keputusan Rapat Komite Pinjaman Dana {{ $shortName }},
    Kec. {{ $districtName }} Kab. {{ $regencyName }},
    yang dilaksanakan pada hari {{ $hariCair }},
    tanggal {{ $tglCairLabel }},
</div>

<div style="text-align: justify; font-size: 14px; margin-top: 10px;">
    Yang bertanda tangan dibawah ini, kami :
</div>

{{-- PIHAK PERTAMA --}}
<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 14px; margin-top: 5px;">
    <tr>
        <td width="20" style="vertical-align: top;">1.</td>
        <td>
            <table border="0" width="100%" cellspacing="0" cellpadding="0">
                <tr>
                    <td width="90">Nama</td>
                    <td width="10" align="center">:</td>
                    <td>{{ '' }}</td>
                </tr>
                <tr>
                    <td>Jabatan</td>
                    <td align="center">:</td>
                    <td>Ketua {{ $shortName }},
                        Kec. {{ $districtName }} Kab. {{ $regencyName }}.</td>
                </tr>
            </table>
        </td>
    </tr>
</table>

<div style="text-align: justify; font-size: 14px; margin-top: 5px; margin-left: 20px;">
    Bertindak untuk dan atas nama {{ $shortName }},
    Selanjutnya disebut: <b><i><u>PIHAK PERTAMA</u></i></b> atau <b><i><u>{{ strtoupper($shortName) }}</u></i></b>
</div>

{{-- PIHAK KEDUA --}}
<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 14px; margin-top: 10px;">
    <tr>
        <td width="20" style="vertical-align: top;">2.</td>
        <td>
            <table border="0" width="100%" cellspacing="0" cellpadding="0">
                <tr>
                    <td width="90">Nama</td>
                    <td width="10" align="center">:</td>
                    <td>{{ $committeeChair }}</td>
                </tr>
                <tr>
                    <td>Alamat</td>
                    <td align="center">:</td>
                    <td>{{ $lokasiKelompok }}</td>
                </tr>
                <tr>
                    <td>Jabatan</td>
                    <td align="center">:</td>
                    <td>Ketua Kelompok</td>
                </tr>
            </table>
        </td>
    </tr>
</table>

<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 14px; margin-top: 3px;">
    <tr>
        <td width="20" style="vertical-align: top;">3.</td>
        <td>
            <table border="0" width="100%" cellspacing="0" cellpadding="0">
                <tr>
                    <td width="90">Nama</td>
                    <td width="10" align="center">:</td>
                    <td>{{ $committeeTreasurer }}</td>
                </tr>
                <tr>
                    <td>Alamat</td>
                    <td align="center">:</td>
                    <td>{{ $lokasiKelompok }}</td>
                </tr>
                <tr>
                    <td>Jabatan</td>
                    <td align="center">:</td>
                    <td>Bendahara Kelompok</td>
                </tr>
            </table>
        </td>
    </tr>
</table>

<div style="text-align: justify; font-size: 14px; margin-top: 5px; margin-left: 20px;">
    Bertindak untuk dan atas nama Kelompok {{ $group['name'] ?? '' }},
    Desa
    {{ $group['village'] ?? '' }}
    Kec. {{ $districtName }} Kab. {{ $regencyName }}.
</div>

<div style="text-align: justify; font-size: 14px; margin-top: 10px; margin-left: 20px;">
    Selanjutnya disebut: <b><i><u>PIHAK KEDUA</u></i></b> atau <b><i><u>PEMINJAM.</u></i></b>
</div>

<div style="text-align: justify; font-size: 14px; margin-top: 10px;">
    Dalam perjanjian ini diuraikan hal-hal sebagai berikut :
</div>

{{-- PASAL 1 --}}
<div style="text-align: center; font-size: 14px; margin-top: 10px;">
    <b>Pasal 1</b>
</div>

<table border="0" width="100%" cellspacing="0" cellpadding="2" style="font-size: 14px; margin-top: 5px;">
    <tr>
        <td width="20" style="vertical-align: top;">1.</td>
        <td style="text-align: justify;">
            PIHAK PERTAMA memberikan pinjaman kepada PIHAK KEDUA dan PIHAK KEDUA menerima pinjaman tersebut berupa
            uang sebesar <b>Rp. {{ number_format($alokasi, 0, ',', '.') }}</b>
            (<i>{{ IndonesianNumber::spelledOut((float) $alokasi) }}</i>)
            selanjutnya disebut <b><i><u>PINJAMAN</u></i></b>;
        </td>
    </tr>
    <tr>
        <td style="vertical-align: top;">2.</td>
        <td style="text-align: justify;">
            PINJAMAN tersebut diangsur selama <b>{{ $jangka }} ({{ IndonesianNumber::spelledOut((float) $jangka) }}) {{ $satuanJangka }}</b>,
            dengan angsuran pokok dan angsuran bunga, selanjutnya disebut <b><i><u>ANGSURAN</u></i></b>;
        </td>
    </tr>
</table>

{{-- PASAL 2 --}}
<div style="text-align: center; font-size: 14px; margin-top: 10px;">
    <b>Pasal 2</b>
</div>

<table border="0" width="100%" cellspacing="0" cellpadding="2" style="font-size: 14px; margin-top: 5px;">
    <tr>
        <td width="20" style="vertical-align: top;">1.</td>
        <td style="text-align: justify;">
            PEMINJAM dikenakan biaya administrasi atau tata usaha penjadwalan ulang pinjaman
            sebesar 1,5% dari pokok PINJAMAN;
        </td>
    </tr>
    <tr>
        <td style="vertical-align: top;">2.</td>
        <td style="text-align: justify;">
            Atas PINJAMAN tersebut PEMINJAM dikenakan Bunga sebesar
            <b>{{ $jasaPerPeriode }}%</b> dari pokok PINJAMAN per {{ $satuanJangka }} secara menetap (flat);
        </td>
    </tr>
    <tr>
        <td style="vertical-align: top;">3.</td>
        <td style="text-align: justify;">
            Setiap keterlambatan pembayaran ANGSURAN dikenakan sanksi sesuai ketentuan
            Pinjaman Kelompok DBM yang telah ditetapkan oleh {{ strtoupper($shortName) }};
        </td>
    </tr>
</table>

{{-- PASAL 3 --}}
<div style="text-align: center; font-size: 14px; margin-top: 10px;">
    <b>Pasal 3</b>
</div>

<div style="text-align: justify; font-size: 14px; margin-top: 5px; margin-left: 20px;">
    Hal &ndash; hal yang tidak diatur dalam perjanjian ini, berlaku ketentuan yang sudah disepakati
    dan sekaligus menjadi bagian yang tidak terpisahkan/addendum dalam ikatan surat perjanjian
    dan/ atau pernyataan terdahulu;
</div>

{{-- PASAL 4 --}}
<div style="text-align: center; font-size: 14px; margin-top: 10px;">
    <b>Pasal 4</b>
</div>

<div style="text-align: justify; font-size: 14px; margin-top: 5px;">
    Bila dikemudian hari terjadi perselisihan yang timbul akibat perjanjian ini, kedua belah pihak
    sepakat menyelesaikan secara musyawarah. Dan, jika diselesaikan secara hukum memilih domisili
    hukum yang tetap dan tidak berubah pada Kantor Pengadilan Negeri di {{ $regencyName }},
    pemilihan mana berlaku pula bagi para ahli waris PEMINJAM;
</div>

<div style="text-align: justify; font-size: 14px; margin-top: 15px;">
    Demikian perjanjian pinjaman penyelesaian ulang ini dibuat dan ditandatangani di :
    {{ $districtName }}, Pada tanggal {{ $tglCairLabel }}.
</div>

{{-- TANDA TANGAN --}}
@if ($signatureHtml)
    {!! $signatureHtml !!}
@else
    <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 14px; margin-top: 20px;"
        class="p">
        <tr>
            <td width="50%" align="center">Pihak Pertama;</td>
            <td width="50%" align="center">Pihak Kedua;</td>
        </tr>
        <tr>
            <td align="center">
                <b>{{ strtoupper($shortName) }}</b>
            </td>
            <td align="center"><b>PEMINJAM,</b></td>
        </tr>
        <tr>
            <td align="center">Ketua;</td>
            <td align="center">
                <div style="font-size: 8px; font-style: italic;">Materai Rp. 10.000,-</div>
            </td>
        </tr>
        <tr>
            <td colspan="2" height="50"></td>
        </tr>
        <tr>
            <td align="center">
                <b>( <u>{{ '' }}</u> )</b>
            </td>
            <td align="center">
                <b>( <u>{{ $committeeChair }}</u> ) X ( <u>{{ $committeeTreasurer }}</u> )</b>
            </td>
        </tr>
    </table>
@endif
@include('reports.pdf.loan_documents.partials.footer')
