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
                        <b>DAFTAR PERKEMBANGAN PIUTANG {{ strtoupper($prod['product_name']) }} REKAP DESA</b>
                    </div>
                    <div style="font-size: 16px;">
                        <b>{{ strtoupper($period_label) }}</b>
                    </div>
                </td>
            </tr>
            <tr><td colspan="3" height="5"></td></tr>
        </table>

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 8px; table-layout: fixed;">
            <thead>
                <tr style="background: rgb(230, 230, 230); font-weight: bold;">
                    <th class="t l b" rowspan="2" width="17%">Kelompok - Loan ID</th>
                    <th class="t l b" rowspan="2" width="2%">Kel</th>
                    <th class="t l b" rowspan="2" width="7%">Alokasi</th>
                    <th class="t l b" colspan="2" width="12%">Target</th>
                    <th class="t l b" colspan="2" width="12%">Real {{ $period_prev_label }}</th>
                    <th class="t l b" colspan="2" width="12%">Real {{ $period_current_label }}</th>
                    <th class="t l b" colspan="2" width="12%">Real {{ $period_cumulative_label }}</th>
                    <th class="t l b" colspan="2" width="12%">Saldo</th>
                    <th class="t l b" rowspan="2" width="2%">%</th>
                    <th class="t l b r" colspan="2" width="12%">Tunggakan</th>
                </tr>
                <tr style="background: rgb(230, 230, 230); font-weight: bold;">
                    <th class="t l b" width="6%">Pokok</th>
                    <th class="t l b" width="6%">Jasa</th>
                    <th class="t l b" width="6%">Pokok</th>
                    <th class="t l b" width="6%">Jasa</th>
                    <th class="t l b" width="6%">Pokok</th>
                    <th class="t l b" width="6%">Jasa</th>
                    <th class="t l b" width="6%">Pokok</th>
                    <th class="t l b" width="6%">Jasa</th>
                    <th class="t l b" width="6%">Pokok</th>
                    <th class="t l b" width="6%">Jasa</th>
                    <th class="t l b" width="6%">Pokok</th>
                    <th class="t l b r" width="6%">Jasa</th>
                </tr>
            </thead>

            <tbody>
                @foreach ($prod['villages'] as $v)
                    @php
                        $loans = $v['loans'] ?? [];
                        $totalAlokasi = $v['alokasi'] ?? 0;
                        $totalTargetPokok = $v['target_pokok'] ?? 0;
                        $totalSubtotalPross = $totalTargetPokok != 0
                            ? (($v['real_kumulatif_pokok'] ?? 0) / $totalTargetPokok)
                            : 1;
                    @endphp

                    @unless (empty($loans))
                        <tr>
                            <td class="t l b" align="left" colspan="15" height="15">
                                {{ $v['village_name'] }}
                            </td>
                        </tr>
                    @endunless

                    @foreach ($loans as $loan)
                        @php
                            $loanPross = ($loan['target_pokok'] ?? 0) != 0
                                ? (($loan['real_kumulatif_pokok'] ?? 0) / $loan['target_pokok'])
                                : 1;
                        @endphp
                        <tr>
                            <td class="t l b" align="left">
                                {{ $loan['group_name'] }} - {{ $loan['loan_number'] }}
                            </td>
                            <td class="t l b" align="center">1</td>
                            <td class="t l b num">{{ number_format($loan['alokasi']) }}</td>
                            <td class="t l b num">{{ number_format($loan['target_pokok']) }}</td>
                            <td class="t l b num">{{ number_format($loan['target_jasa']) }}</td>
                            <td class="t l b num">{{ number_format($loan['real_lalu_pokok']) }}</td>
                            <td class="t l b num">{{ number_format($loan['real_lalu_jasa']) }}</td>
                            <td class="t l b num">{{ number_format($loan['real_ini_pokok']) }}</td>
                            <td class="t l b num">{{ number_format($loan['real_ini_jasa']) }}</td>
                            <td class="t l b num">{{ number_format($loan['real_kumulatif_pokok']) }}</td>
                            <td class="t l b num">{{ number_format($loan['real_kumulatif_jasa']) }}</td>
                            <td class="t l b num">{{ number_format($loan['saldo_pokok']) }}</td>
                            <td class="t l b num">{{ number_format($loan['saldo_jasa']) }}</td>
                            <td class="t l b num">{{ number_format(floor($loanPross * 100)) }}</td>
                            @if (in_array(strtolower((string) ($loan['status'] ?? '')), ['completed', 'paid', 'lunas'], true))
                                <td class="t l b r" colspan="2" align="center">V-LUNAS {{ $loan['tgl_lunas'] }}</td>
                            @elseif (strtolower((string) ($loan['status'] ?? '')) === 'rescheduled')
                                <td class="t l b r" colspan="2" align="center">Rescedulling {{ $loan['tgl_lunas'] }}</td>
                            @elseif (strtolower((string) ($loan['status'] ?? '')) === 'written_off')
                                <td class="t l b r" colspan="2" align="center">Penghapusan {{ $loan['tgl_lunas'] }}</td>
                            @else
                                <td class="t l b num">{{ number_format($loan['tunggakan_pokok']) }}</td>
                                <td class="t l b r num">{{ number_format($loan['tunggakan_jasa']) }}</td>
                            @endif
                        </tr>
                    @endforeach

                    @unless (empty($loans))
                        <tr style="font-weight: bold;">
                            <td class="t l b" align="left" height="15">Aktif s.d. {{ $period_end }}</td>
                            <td class="t l b" align="center">{{ $v['kelompok_count'] ?? 0 }}</td>
                            <td class="t l b num">{{ number_format($totalAlokasi) }}</td>
                            <td class="t l b num">{{ number_format($v['target_pokok'] ?? 0) }}</td>
                            <td class="t l b num">{{ number_format($v['target_jasa'] ?? 0) }}</td>
                            <td class="t l b num">{{ number_format($v['real_lalu_pokok'] ?? 0) }}</td>
                            <td class="t l b num">{{ number_format($v['real_lalu_jasa'] ?? 0) }}</td>
                            <td class="t l b num">{{ number_format($v['real_ini_pokok'] ?? 0) }}</td>
                            <td class="t l b num">{{ number_format($v['real_ini_jasa'] ?? 0) }}</td>
                            <td class="t l b num">{{ number_format($v['real_kumulatif_pokok'] ?? 0) }}</td>
                            <td class="t l b num">{{ number_format($v['real_kumulatif_jasa'] ?? 0) }}</td>
                            <td class="t l b num">{{ number_format($v['saldo_pokok'] ?? 0) }}</td>
                            <td class="t l b num">{{ number_format($v['saldo_jasa'] ?? 0) }}</td>
                            <td class="t l b num">{{ number_format(floor($totalSubtotalPross * 100)) }}</td>
                            <td class="t l b num">{{ number_format($v['tunggakan_pokok'] ?? 0) }}</td>
                            <td class="t l b r num">{{ number_format($v['tunggakan_jasa'] ?? 0) }}</td>
                        </tr>
                    @endunless
                @endforeach
            </tbody>

            <tfoot>
                @php
                    $t = $prod['totals'];
                    $tPross = ($t['target_pokok'] ?? 0) != 0
                        ? ($t['real_kumulatif_pokok'] / $t['target_pokok'])
                        : 1;
                @endphp
                <tr>
                    <td colspan="16" style="padding: 0px !important;">
                        <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 8px; table-layout: fixed;">
                            <tr style="background: rgb(230, 230, 230); font-weight: bold;">
                                <td class="t l b" width="18%" colspan="2" align="center" height="15">J U M L A H</td>
                                <td class="t l b" width="7%" align="right">{{ number_format($t['alokasi']) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['target_pokok']) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['target_jasa']) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['real_lalu_pokok']) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['real_lalu_jasa']) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['real_ini_pokok']) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['real_ini_jasa']) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['real_kumulatif_pokok']) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['real_kumulatif_jasa']) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['saldo_pokok']) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['saldo_jasa']) }}</td>
                                <td class="t l b" width="2%" align="center">{{ number_format(floor($tPross * 100)) }}</td>
                                <td class="t l b" width="6%" align="right">{{ number_format($t['tunggakan_pokok']) }}</td>
                                <td class="t l b r" width="6%" align="right">{{ number_format($t['tunggakan_jasa']) }}</td>
                            </tr>
                            <tr>
                                <td colspan="16">
                                    <div style="margin-top: 16px;"></div>
                                    {!! $tanda_tangan ?? '' !!}
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </tfoot>
        </table>
    @endforeach
@endsection
