@php
    use App\Support\IndonesianDate;

    $documentTitle = $document['label'] ?? 'Surat Keterangan Lunas';
    $documentLabel = $documentTitle;
    $completionDate = $loan['completed_at'] ?: $today;
    $completionDateLabel = IndonesianDate::latin($completionDate);
    $disbursementDateLabel = $tokens['{tgl_cair}'] ?? ($loan['disbursed_at'] ?? '—');
    $principalAmount = number_format((float) $loan['principal_amount'], 0, ',', '.');
    $principalPaid = number_format((float) $loan['principal_paid'], 0, ',', '.');
    $interestDue = number_format((float) $loan['total_interest_due'], 0, ',', '.');
    $interestPaid = number_format((float) $loan['total_interest_paid'], 0, ',', '.');
    $signatureHtml = $signature ?? '';
@endphp

<style>
    * {
        font-family: Arial, Helvetica, sans-serif;
    }

    html {
        margin: 75.59px;
        margin-left: 94.48px;
    }

    ul,
    ol {
        margin-left: -10px;
        page-break-inside: auto !important;
    }

    header {
        position: fixed;
        top: -10px;
        left: 0px;
        right: 0px;
    }

    table tr th,
    table tr td {
        padding: 2px 4px;
    }

    table.p tr th,
    table.p tr td {
        padding: 4px 4px;
    }

    table.p0 tr th,
    table.p0 tr td {
        padding: 0px !important;
    }

    .break {
        page-break-after: always;
    }

    li {
        text-align: justify;
    }

    .l {
        border-left: 1px solid #000;
    }

    .t {
        border-top: 1px solid #000;
    }

    .r {
        border-right: 1px solid #000;
    }

    .b {
        border-bottom: 1px solid #000;
    }
</style>

<title>{{ $documentLabel }}</title>

<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr>
        <td colspan="4" align="center">
            <div style="font-size: 18px;">
                <b>{{ $documentLabel }}</b>
            </div>
            <div style="font-size: 16px;">
                <b>PINJAMAN KELOMPOK {{ strtoupper($loan['product_code']) }}</b>
            </div>
        </td>
    </tr>
    <tr>
        <td colspan="4" height="8"></td>
    </tr>
</table>

<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr>
        <td width="120">Nomor SPK</td>
        <td width="5" align="center">:</td>
        <td width="180"><b>{{ $loan['loan_number'] }}</b></td>
        <td width="90">Loan ID</td>
        <td width="5" align="center">:</td>
        <td><b>{{ $loan['id'] }}</b></td>
    </tr>
    <tr>
        <td>Nama Kelompok</td>
        <td align="center">:</td>
        <td><b>{{ $group['name'] }}</b></td>
        <td>Desa</td>
        <td align="center">:</td>
        <td><b>{{ $group['village'] }}</b></td>
    </tr>
    <tr>
        <td>Produk</td>
        <td align="center">:</td>
        <td><b>{{ $loan['product_name'] }}</b></td>
        <td>Tanggal Lunas</td>
        <td align="center">:</td>
        <td><b>{{ $completionDateLabel }}</b></td>
    </tr>
</table>

<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr>
        <td colspan="4" height="12"></td>
    </tr>
    <tr>
        <td colspan="4">
            Dengan mempertimbangkan Standar Operasional Prosedur (SOP) yang berlaku, dengan ini
            <b>{{ $identity['legal_name'] }}</b> menyatakan dengan sebenar-benarnya bahwa pinjaman tersebut
            di atas telah dinyatakan <b>LUNAS</b> beserta seluruh hak dan kewajibannya.
        </td>
    </tr>
</table>

<table border="1" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr>
        <th width="15%" height="20">Komponen</th>
        <th width="25%">Target</th>
        <th width="25%">Realisasi</th>
        <th width="20%">Saldo</th>
        <th width="15%">Keterangan</th>
    </tr>
    <tr>
        <td>Pokok</td>
        <td align="right">{{ $principalAmount }}</td>
        <td align="right">{{ $principalPaid }}</td>
        <td align="right">0</td>
        <td align="center">Lunas</td>
    </tr>
    <tr>
        <td>Jasa</td>
        <td align="right">{{ $interestDue }}</td>
        <td align="right">{{ $interestPaid }}</td>
        <td align="right">0</td>
        <td align="center">Lunas</td>
    </tr>
</table>

<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr>
        <td colspan="2" height="16"></td>
    </tr>
    <tr>
        <td>
            Pinjaman tersebut di atas telah kami nyatakan LUNAS dan Surat Perjanjian Kredit (SPK)
            nomor <b>{{ $loan['loan_number'] }}</b> tanggal <b>{{ $disbursementDateLabel }}</b>
            dinyatakan selesai beserta seluruh hak dan kewajibannya.
        </td>
    </tr>
</table>

@if ($signatureHtml)
    {!! $signatureHtml !!}
@else
    <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
        <tr>
            <td height="20">&nbsp;</td>
        </tr>
        <tr>
            <td align="center">{{ $identity['district_name'] }}, {{ $today_label }}</td>
        </tr>
        <tr>
            <td align="center">Mengetahui,</td>
        </tr>
        <tr>
            <td height="45">&nbsp;</td>
        </tr>
        <tr>
            <td align="center"><b>{{ $tokens['{ketua_pengurus}'] }}</b></td>
        </tr>
    </table>
@endif

@include('reports.pdf.loan_documents.partials.footer')
