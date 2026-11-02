@php
    $loanLabel = $loan !== null ? ($loan['product_code'] ?: $loan['product_name'] ?? '') . '-' . $loan['id'] : '';
    $prosentaseJasa = ($loan['service_rate_total'] ?? 0) > 0 && ($loan['term_months'] ?? 0) > 0
        ? ($loan['service_rate_total'] / $loan['term_months'])
        : 0;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>LAPORAN PERKEMBANGAN PINJAMAN PER KELOMPOK</title>
    <style>
        * { font-family: Arial, Helvetica, sans-serif; }
        html { margin: 75.59px; margin-left: 94.48px; }
        body { font-size: 11px; }
        table tr th, table tr td { padding: 2px 4px; }
        .l { border-left: 1px solid #000; }
        .t { border-top: 1px solid #000; }
        .r { border-right: 1px solid #000; }
        .b { border-bottom: 1px solid #000; }
    </style>
</head>
<body>
    <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
        <tr>
            <td colspan="3" align="center">
                <div style="font-size: 18px;">
                    LAPORAN PERKEMBANGAN PINJAMAN PER KELOMPOK
                </div>
                <div style="font-size: 18px; font-weight: bolder; text-transform: uppercase;">
                    KELOMPOK {{ $loan['product_name'] ?? '' }} {{ $loan['group_name'] ?? '' }}
                    Desa {{ $loan['village_name'] ?? '' }}
                </div>
            </td>
        </tr>
        <tr>
            <td colspan="3" height="5"></td>
        </tr>
    </table>
    <table border="0" width="90%" align="center" cellspacing="0" cellpadding="0" style="font-size: 11px;">
        <tr>
            <td width="30">&nbsp;</td>
            <td width="50">Kd. Kelompok</td>
            <td width="100">: &nbsp;
                <b>{{ $loan['group_code'] ?? '' }}</b>
            </td>
            <td width="50">Loan ID</td>
            <td width="100">: &nbsp;
                <b>{{ $loanLabel }}</b>
            </td>
        </tr>
        <tr>
            <td width="30">&nbsp;</td>
            <td width="50">Nama Kelompok</td>
            <td width="100">: &nbsp;
                <b>{{ $loan['group_name'] ?? '' }}</b>
            </td>
            <td width="50">Nomor SPK</td>
            <td width="100">: &nbsp;
                <b>{{ $loan['loan_number'] ?? '' }}</b>
            </td>
        </tr>
        <tr>
            <td width="30">&nbsp;</td>
            <td width="50">Alamat</td>
            <td width="100">: &nbsp;
                <b>{{ $loan['group_address'] ?? '' }}</b>
            </td>
            <td width="50">Tanggal Cair</td>
            <td width="100">: &nbsp;
                <b>{{ $loan['disbursed_at_label'] ?? '' }}</b>
            </td>
        </tr>
        <tr>
            <td width="30">&nbsp;</td>
            <td width="50">Desa</td>
            <td width="100">: &nbsp;
                <b>{{ $loan['village_name'] ?? '' }}</b>
            </td>
            <td width="50">Alokasi Pinjaman </td>
            <td width="100">: &nbsp;
                <b>{{ number_format($loan['principal_amount'] ?? 0, 0, ',', '.') }}</b>
            </td>
        </tr>
        <tr>
            <td width="30">&nbsp;</td>
            <td width="50">Telpon/SMS </td>
            <td width="100">: &nbsp;
                <b>{{ $identity['phone'] ?? '' }}</b>
            </td>
            <td width="50">Prosentase, Jenis Jasa</td>
            <td width="100">: &nbsp;
                <b>{{ number_format($prosentaseJasa, 2, ',', '.') }}% / Bulan,
                    {{ $loan['installment_method'] ?? '' }}</b>
            </td>
        </tr>
        <tr>
            <td width="30">&nbsp;</td>
            <td width="50">Nama Ketua</td>
            <td width="100">: &nbsp;
                <b>{{ $tokens['{nama_ketua}'] ?? '' }}</b>
            </td>
            <td width="50">Sistem Angsuran</td>
            <td width="100">: &nbsp;
                <b>{{ $loan['installment_method'] ?? '' }} ({{ $loan['term_months'] ?? 0 }} Bulan)</b>
            </td>
        </tr>
        <tr>
            <td width="30">&nbsp;</td>
            <td width="50">Nama Sekretaris </td>
            <td width="100">: &nbsp;
                <b>{{ $tokens['{nama_sekretaris}'] ?? '' }}</b>
            </td>
            <td width="50">Jumlah Angsuran </td>
            <td width="100">: &nbsp;
                <b>
                    Rp. {{ number_format((float) floor(((float) ($loan['principal_amount'] ?? 0)) / max(1, (int) ($loan['term_months'] ?? 1))), 0, ',', '.') }} x
                    {{ $loan['term_months'] ?? 0 }}
                </b>
            </td>
        </tr>
    </table>
    <table border="0" width="98%" align="center" cellspacing="0" cellpadding="0" style="font-size: 11px;">
        <tr style="font-weight: bold;">
            <td class=" l t b" rowspan="2" width="10" align="center">KE</td>
            <td class=" l t b" rowspan="2" width="150" align="center">BULAN</td>
            <td class=" l t b" colspan="2" width="100" align="center">TARGET</td>
            <td class=" l t b" colspan="2" width="100" align="center">REALISASI</td>
            <td class=" l t b" rowspan="2" width="100" align="center">SALDO PINJAMAN</td>
            <td class=" l t r b" colspan="2" width="100" align="center">TUNGGAKAN</td>
        </tr>
        <tr style="font-weight: bold;">
            <td class=" l b" align="center">POKOK</td>
            <td class=" l b" align="center">JASA</td>
            <td class=" l b" align="center">POKOK</td>
            <td class=" l b" align="center">JASA</td>
            <td class=" l b" align="center">POKOK</td>
            <td class=" l r b" align="center">JASA</td>
        </tr>
        @foreach ($lpp['rows'] as $ra)
            <tr>
                <td class="l" align="center">{{ $ra['number'] }}.</td>
                <td class="l" align="left">{{ $ra['due_date_label'] }}</td>
                <td class="l" align="right">{{ number_format($ra['target_pokok'], 0, ',', '.') }}</td>
                <td class="l" align="right">{{ number_format($ra['target_jasa'], 0, ',', '.') }}</td>
                <td class="l" align="right">{{ number_format($ra['real_pokok'], 0, ',', '.') }}</td>
                <td class="l" align="right">{{ number_format($ra['real_jasa'], 0, ',', '.') }}</td>
                <td class="l" align="right">{{ number_format($ra['saldo_pokok'], 0, ',', '.') }}</td>
                <td class="l" align="right">{{ number_format($ra['tunggakan_pokok'], 0, ',', '.') }}</td>
                <td class="l r" align="right">{{ number_format($ra['tunggakan_jasa'], 0, ',', '.') }}</td>
            </tr>
        @endforeach
        <tr style="font-weight: bold;">
            <td class="l t b" align="center" colspan="2" height="20">
                REKAPITULASI
            </td>
            <td class="t l b" align="right">{{ number_format($lpp['target_pokok'], 0, ',', '.') }}</td>
            <td class="t l b" align="right">{{ number_format($lpp['target_jasa'], 0, ',', '.') }}</td>
            <td class="t l b" align="right">{{ number_format($lpp['real_pokok'], 0, ',', '.') }}</td>
            <td class="t l b" align="right">{{ number_format($lpp['real_jasa'], 0, ',', '.') }}</td>
            <td class="t l b" align="right">{{ number_format($lpp['saldo_pokok'], 0, ',', '.') }}</td>
            <td class="t l b" align="right">{{ number_format($lpp['tunggakan_pokok'], 0, ',', '.') }}</td>
            <td class="t l b r" align="right">{{ number_format($lpp['tunggakan_jasa'], 0, ',', '.') }}</td>
        </tr>
    </table>
</body>
</html>
