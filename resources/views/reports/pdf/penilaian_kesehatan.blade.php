@extends('reports.pdf.layout')

@section('content')
    @php
        $fd = $financial_data ?? [];
        $tunggakan = (float) ($fd['tunggakan_pokok'] ?? 0);
        $saldoPokok = (float) ($fd['saldo_pokok'] ?? 0);
        $ckp = (float) ($fd['ckpn'] ?? 0);
        $biaya = (float) ($fd['biaya'] ?? 0);
        $pendapatan = (float) ($fd['pendapatan'] ?? 0);
        $surplus = (float) ($fd['surplus'] ?? 0);
        $asetEkonomi = (float) ($fd['total_aset'] ?? 0);
        $modalAwal = (float) ($fd['total_ekuitas'] ?? 0) - $surplus;

        // Ambang batas klasifikasi tiap rasio (persis mengikuti format legacy).
        $grid = [
            [
                'rasio' => 'Rasio Saldo Piutang Berisiko',
                'params' => [
                    ['label' => 'a. Tunggakan', 'value' => $tunggakan],
                    ['label' => 'b. Saldo piutang', 'value' => $saldoPokok],
                ],
                'pct_label' => 'Persentase (a/bx100%)',
                'sehat' => ['R < 5% skor 40', 'R < 10% skor 35'],
                'cukup' => ['R < 12.5% skor 30', 'R < 15% skor 25'],
                'kurang' => ['R < 17.5% skor 20', 'R < 20% skor 15'],
                'tidak' => ['R < 25% skor 10', 'R >= 25% skor 0'],
            ],
            [
                'rasio' => 'Rasio Cadangan Kerugian Piutang',
                'params' => [
                    ['label' => 'a. CKP yang dimiliki', 'value' => $ckp],
                    ['label' => 'b. Risiko kolektibilitas', 'value' => $saldoPokok],
                ],
                'pct_label' => 'Persentase (a/bx100%)',
                'sehat' => ['R >= 100% skor 20'],
                'cukup' => ['R > 90% skor 15', 'R > 80% skor 12.5'],
                'kurang' => ['R > 70% skor 10', 'R > 60% skor 7.5'],
                'tidak' => ['R > 50% skor 5', 'R <= 50% skor 0'],
            ],
            [
                'rasio' => 'Rasio Laba Bersih Terhadap Kekayaan Bumdesma',
                'params' => [
                    ['label' => 'a. Laba berjalan', 'value' => $surplus],
                    ['label' => 'b. Risiko kolektibilitas', 'value' => $saldoPokok],
                    ['label' => 'c. CKP yang dimiliki', 'value' => $ckp],
                    ['label' => 'd. Aset produktif', 'value' => $asetEkonomi],
                ],
                'pct_label' => 'Persentase (a-(b-c)/dx100%)',
                'sehat' => ['R > 1% skor 10', 'R > 0.75% skor 8.75'],
                'cukup' => ['R > 0.6% skor 7.5', 'R > 0.45% skor 6.25'],
                'kurang' => ['R > 0.3% skor 5', 'R > 0.15% skor 3.75'],
                'tidak' => ['R > 0% skor 2.5', 'R <= 0% skor 0'],
            ],
            [
                'rasio' => 'Rasio Beban Operasi',
                'params' => [
                    ['label' => 'a. Akumulasi beban', 'value' => $biaya],
                    ['label' => 'b. Akumulasi pendapatan', 'value' => $pendapatan],
                ],
                'pct_label' => 'Persentase (a/bx100%)',
                'sehat' => ['R < 60% skor 10', 'R < 65% skor 8.75'],
                'cukup' => ['R < 70% skor 6.25', 'R < 75% skor 5.25'],
                'kurang' => ['R < 80% skor 5', 'R < 85% skor 3.75'],
                'tidak' => ['R < 95% skor 2.5', 'R >= 95% skor 0'],
            ],
            [
                'rasio' => 'Rasio Saldo Piutang Terhadap Kekayaan Bumdesma Non Investasi',
                'params' => [
                    ['label' => 'a. Saldo piutang usaha', 'value' => $saldoPokok],
                    ['label' => 'b. Aset produktif non investasi', 'value' => $asetEkonomi],
                ],
                'pct_label' => 'Persentase (a/bx100%)',
                'sehat' => ['R >= 85% skor 10'],
                'cukup' => ['R > 80% skor 7.5', 'R > 75% skor 6.5'],
                'kurang' => ['R > 70% skor 5', 'R > 60% skor 3.75'],
                'tidak' => ['R > 60% skor 2.5', 'R <= 60% skor 0'],
            ],
            [
                'rasio' => 'Rasio Kekayaan Bersih Budesma',
                'params' => [
                    ['label' => 'a. Aset produktif non investasi', 'value' => $asetEkonomi],
                    ['label' => 'b. Risiko kolektibilitas', 'value' => $saldoPokok],
                    ['label' => 'c. Modal disetor bumdesma', 'value' => $modalAwal],
                ],
                'pct_label' => 'Persentase ((a-b)/cx100%)',
                'sehat' => ['R > 110% skor 10', 'R > 107.5% skor 8.75'],
                'cukup' => ['R > 105% skor 7.5', 'R > 102% skor 6.25'],
                'kurang' => ['R > 100% skor 5', 'R > 97.5% skor 3.75'],
                'tidak' => ['R > 95% skor 2.5', 'R < 95% skor 0'],
            ],
        ];
    @endphp

    <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 10px;">
        <tr>
            <td colspan="3" align="center">
                <div style="font-size: 18px; font-weight: bold;">PENILAIAN KESEHATAN</div>
                <div style="font-size: 16px; font-weight: bold;">{{ strtoupper($identity['legal_name'] ?? $identity['short_name'] ?? '') }}</div>
                <div style="font-size: 16px; font-weight: bold;">{{ strtoupper($period_label) }}</div>
            </td>
        </tr>
        <tr>
            <td colspan="3" height="5"></td>
        </tr>
    </table>

    <table width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
        <thead>
            <tr style="background: rgb(232, 232, 232)">
                <th class="t l b" rowspan="2" width="3%">No</th>
                <th class="t l b" rowspan="2" width="22%">Rasio</th>
                <th class="t l b" rowspan="2" width="25%">Parameter</th>
                <th class="t l b" colspan="4" width="40%">Klasifikasi Tingkat Kesehatan</th>
                <th class="t l b" rowspan="2" width="5%">Skor</th>
                <th class="t l b r" rowspan="2" width="5%">Status</th>
            </tr>
            <tr style="background: rgb(232, 232, 232)">
                <th class="t l b" width="10%">Sehat</th>
                <th class="t l b" width="10%">Cukup Sehat</th>
                <th class="t l b" width="10%">Kurang Sehat</th>
                <th class="t l b" width="10%">Tidak Sehat</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($grid as $i => $row)
                @php $ind = $indicators[$i] ?? ['value' => 0, 'score' => 0, 'status' => '—']; @endphp
                <tr>
                    <td class="t l b" align="center" rowspan="2">{{ $i + 1 }}</td>
                    <td class="t l b" rowspan="2" align="center">{{ $row['rasio'] }}</td>
                    <td class="t l b">
                        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 10px;">
                            @foreach ($row['params'] as $param)
                                <tr>
                                    <td>{{ $param['label'] }}</td>
                                    <td align="right">{{ number_format($param['value'], 2) }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </td>
                    <td class="t l b" rowspan="2">
                        @foreach ($row['sehat'] as $line)
                            <div>{{ $line }}</div>
                        @endforeach
                    </td>
                    <td class="t l b" rowspan="2">
                        @foreach ($row['cukup'] as $line)
                            <div>{{ $line }}</div>
                        @endforeach
                    </td>
                    <td class="t l b" rowspan="2">
                        @foreach ($row['kurang'] as $line)
                            <div>{{ $line }}</div>
                        @endforeach
                    </td>
                    <td class="t l b" rowspan="2">
                        @foreach ($row['tidak'] as $line)
                            <div>{{ $line }}</div>
                        @endforeach
                    </td>
                    <td class="t l b" rowspan="2" align="center">{{ $ind['score'] }}</td>
                    <td class="t l b r" rowspan="2" align="center">{{ $ind['status'] }}</td>
                </tr>
                <tr>
                    <td class="t l b" height="8">
                        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 10px;">
                            <tr>
                                <td>{{ $row['pct_label'] }}</td>
                                <td align="right">{{ number_format((float) $ind['value'], 2) }}%</td>
                            </tr>
                        </table>
                    </td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr style="background: rgb(232, 232, 232); font-weight: bold;">
                <th class="t l b" colspan="4" align="left">Komulatif skor dalam parameter Bumdesma dengan usaha utama DBM</th>
                <th class="t l b" align="center">&gt; 87.5 - 100</th>
                <th class="t l b" align="center">&gt; 62.5 - 87.5</th>
                <th class="t l b" align="center">&gt; 37.5 - 62.5</th>
                <th class="t l b" align="center">&lt;= 37.5</th>
                <th class="t l b" align="center">{{ $total_score }}</th>
                <th class="t l b r" align="center">{{ $predicate }}</th>
            </tr>
        </tfoot>
    </table>

    <table border="0" width="100%" style="margin-top: 25px; font-size: 10px;">
        <tr>
            <td style="width: 50%;" align="center">
                <div>Mengetahui,</div>
                <div><b>Badan Pengawas</b></div>
                <div style="height: 45px;"></div>
                <div><u>( {{ $identity['supervisor_name'] ?? '........................' }} )</u></div>
            </td>
            <td style="width: 50%;" align="center">
                <div>{{ $identity['district_name'] ?? '' }}, {{ date('d F Y') }}</div>
                <div><b>Direktur Utama</b></div>
                <div style="height: 45px;"></div>
                <div><u>( {{ $identity['director_name'] ?? '........................' }} )</u></div>
            </td>
        </tr>
    </table>
@endsection
