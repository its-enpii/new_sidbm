@extends('reports.pdf.layout')

@section('content')
    <style>
        html { margin-left: 40px; margin-right: 40px; }
        .num { text-align: right; white-space: nowrap; }
    </style>

    @foreach ($products as $idx => $prod)
        @if ($idx > 0)
            <div class="break"></div>
        @endif

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
            <tr>
                <td colspan="3" align="center">
                    <div style="font-size: 18px;">
                        <b>
                            DAFTAR KOLEKTIBILITAS REKAP KELOMPOK {{ strtoupper($prod['product_name']) }}
                            {{ $weekly ? 'MINGGUAN' : '' }}
                        </b>
                    </div>
                    <div style="font-size: 16px;">
                        <b>{{ strtoupper($period_label) }}</b>
                    </div>
                </td>
            </tr>
            <tr><td colspan="3" height="5"></td></tr>
        </table>

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
            <thead>
                <tr>
                    <th class="t l b" rowspan="2" width="2%">No</th>
                    <th class="t l b" rowspan="2" width="23%">Kelompok - Loan ID</th>
                    <th class="t l b" rowspan="2" width="10%">Tanggal Cair</th>
                    <th class="t l b" rowspan="2" width="10%">Alokasi</th>
                    <th class="t l b" rowspan="2" width="10%">Saldo</th>
                    <th class="t l b" rowspan="2" width="2%">%</th>
                    <th class="t l b" colspan="2" width="16%">Tunggakan</th>
                    <th class="t l b" rowspan="2" width="3%">Nb</th>
                    <th class="t l b" width="8%">Lancar</th>
                    <th class="t l b" width="8%">Diragukan</th>
                    <th class="t l b r" width="8%">Macet</th>
                </tr>
                <tr>
                    <th class="t l b" width="8%">Pokok</th>
                    <th class="t l b" width="8%">Jasa</th>
                    <th class="t l b">(Menunggak 1-3)</th>
                    <th class="t l b">(Menunggak 4-5)</th>
                    <th class="t l b r">(Menunggak 6+)</th>
                </tr>
            </thead>

            <tbody>
                @php $nomor = 1; @endphp
                @foreach ($prod['villages'] as $village)
                    <tr style="font-weight: bold;">
                        <td class="t l b r" colspan="12" align="left" height="15">
                            {{ $village['village_code'] }}. {{ $village['village_name'] }}
                        </td>
                    </tr>
                    @foreach ($village['loans'] as $loan)
                        <tr>
                            <td class="t l b" align="center">{{ $nomor++ }}</td>
                            <td class="t l b" align="left">{{ $loan['group_name'] }} - {{ $loan['loan_id'] }}</td>
                            <td class="t l b" align="center">{{ $loan['disbursed_at'] ? date('d/m/y', strtotime($loan['disbursed_at'])) : '' }}</td>
                            <td class="t l b num">{{ number_format($loan['alokasi'], 2) }}</td>
                            <td class="t l b num">{{ number_format($loan['saldo'], 2) }}</td>
                            <td class="t l b" align="center">{{ $loan['percent'] }}</td>
                            <td class="t l b num">{{ number_format($loan['tunggakan_pokok'], 2) }}</td>
                            <td class="t l b num">{{ number_format($loan['tunggakan_jasa'], 2) }}</td>
                            <td class="t l b" align="center">{{ $loan['months_late'] }}</td>
                            <td class="t l b num">{{ number_format($loan['kolek1_lancar'], 2) }}</td>
                            <td class="t l b num">{{ number_format($loan['kolek2_diragukan'], 2) }}</td>
                            <td class="t l b r num">{{ number_format($loan['kolek3_macet'], 2) }}</td>
                        </tr>
                    @endforeach
                    <tr style="font-weight: bold;">
                        <td class="t l b" colspan="3" align="left" height="15">Jumlah {{ $village['village_name'] }}</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['alokasi'], 2) }}</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['saldo'], 2) }}</td>
                        <td class="t l b" align="center">
                            {{ $village['subtotal']['alokasi'] > 0 ? number_format(floor(($village['subtotal']['saldo'] / $village['subtotal']['alokasi']) * 100)) : 0 }}
                        </td>
                        <td class="t l b num">{{ number_format($village['subtotal']['tunggakan_pokok'], 2) }}</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['tunggakan_jasa'], 2) }}</td>
                        <td class="t l b" align="center">&nbsp;</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['kolek1_lancar'], 2) }}</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['kolek2_diragukan'], 2) }}</td>
                        <td class="t l b r num">{{ number_format($village['subtotal']['kolek3_macet'], 2) }}</td>
                    </tr>
                @endforeach

                @php
                    $tAlokasi = $prod['totals']['alokasi'] ?? 0;
                    $tSaldo = $prod['totals']['saldo'] ?? 0;
                    $tPros = $tAlokasi > 0 ? $tSaldo / $tAlokasi : 0;
                    $tK1 = $prod['totals']['kolek1_lancar'] ?? 0;
                    $tK2 = $prod['totals']['kolek2_diragukan'] ?? 0;
                    $tK3 = $prod['totals']['kolek3_macet'] ?? 0;
                @endphp
                <tr>
                    <td colspan="12" style="padding: 0px !important;">
                        <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
                            <tr style="background: rgb(232,232,232); font-weight: bold;">
                                <td class="t l b" width="24%" align="center" height="20">J U M L A H</td>
                                <td class="t l b" width="10%" align="right">{{ number_format($tAlokasi) }}</td>
                                <td class="t l b" width="10%" align="right">{{ number_format($tSaldo) }}</td>
                                <td class="t l b" width="4%" align="center">{{ number_format(floor($tPros * 100)) }}</td>
                                <td class="t l b" width="10%" align="right">{{ number_format($prod['totals']['tunggakan_pokok'] ?? 0) }}</td>
                                <td class="t l b" width="10%" align="right">{{ number_format($prod['totals']['tunggakan_jasa'] ?? 0) }}</td>
                                <td class="t l b" width="10%" align="right">{{ number_format($tK1) }}</td>
                                <td class="t l b" width="10%" align="right">{{ number_format($tK2) }}</td>
                                <td class="t l b r" width="10%" align="right">{{ number_format($tK3) }}</td>
                            </tr>
                            <tr style="background: rgb(232,232,232); font-weight: bold;">
                                <td class="t l b" align="center" rowspan="2" height="20">Resiko Pinjaman</td>
                                <td class="t l b" colspan="5" align="center">(Lancar + Diragukan + Macet)</td>
                                <td class="t l b" align="center">Lancar * 0%</td>
                                <td class="t l b" align="center">Diragukan * 50%</td>
                                <td class="t l b r" align="center">Macet * 100%</td>
                            </tr>
                            <tr style="background: rgb(232,232,232); font-weight: bold;">
                                <td class="t l b" align="center" colspan="5">
                                    {{ number_format(($tK1 * 0) / 100 + ($tK2 * 50) / 100 + ($tK3 * 100) / 100) }}
                                </td>
                                <td class="t l b" align="center">{{ number_format(($tK1 * 0) / 100) }}</td>
                                <td class="t l b" align="center">{{ number_format(($tK2 * 50) / 100) }}</td>
                                <td class="t l b r" align="center">{{ number_format(($tK3 * 100) / 100) }}</td>
                            </tr>
                            <tr>
                                <td colspan="9">
                                    <div style="margin-top: 16px;"></div>
                                    {!! $tanda_tangan ?? '' !!}
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </tbody>
        </table>
    @endforeach
@endsection
