@extends('reports.pdf.layout', ['title' => 'Neraca Saldo (Lajur)', 'identity' => $identity, 'period' => $period])

@section('content')
<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr>
        <td colspan="7" align="center">
            {{-- Sepuluh kolom legacy (Neraca Saldo | Laba Rugi | Neraca) = neraca saldo lajur,
                 bukan neraca posisi keuangan; judul disamakan dengan identitas dokumen. --}}
            <div style="font-size: 18px;"><b>NERACA SALDO</b></div>
            <div style="font-size: 16px;"><b>{{ strtoupper($period['period_label'] ?? '') }}</b></div>
        </td>
    </tr>
    <tr><td colspan="7" height="5"></td></tr>
    <tr style="background: rgb(230, 230, 230); font-weight: bold;">
        <th rowspan="2" class="t l b" width="40%" height="30">Rekening</th>
        <th colspan="2" class="t l b" width="20%">Neraca Saldo</th>
        <th colspan="2" class="t l b" width="20%">Laba Rugi</th>
        <th colspan="2" class="t l b r" width="20%">Neraca</th>
    </tr>
    <tr style="background: rgb(230, 230, 230); font-weight: bold;">
        <th class="t l b" width="10%">Debit</th>
        <th class="t l b" width="10%">Kredit</th>
        <th class="t l b" width="10%">Debit</th>
        <th class="t l b" width="10%">Kredit</th>
        <th class="t l b" width="10%">Debit</th>
        <th class="t l b r" width="10%">Kredit</th>
    </tr>
    @foreach($rows as $idx => $row)
        <tr>
            <td class="t l b">{{ $row['code'] }}. {{ $row['name'] }}</td>
            <td class="t l b" align="right">
                @if($row['ns_debit'] < 0)({{ number_format(abs($row['ns_debit']), 2) }})@else{{ number_format($row['ns_debit'], 2) }}@endif
            </td>
            <td class="t l b" align="right">
                @if($row['ns_credit'] < 0)({{ number_format(abs($row['ns_credit']), 2) }})@else{{ number_format($row['ns_credit'], 2) }}@endif
            </td>
            <td class="t l b" align="right">
                @if($row['lr_debit'] < 0)({{ number_format(abs($row['lr_debit']), 2) }})@else{{ number_format($row['lr_debit'], 2) }}@endif
            </td>
            <td class="t l b" align="right">
                @if($row['lr_credit'] < 0)({{ number_format(abs($row['lr_credit']), 2) }})@else{{ number_format($row['lr_credit'], 2) }}@endif
            </td>
            <td class="t l b" align="right">
                @if($row['bs_debit'] < 0)({{ number_format(abs($row['bs_debit']), 2) }})@else{{ number_format($row['bs_debit'], 2) }}@endif
            </td>
            <td class="t l b r" align="right">
                @if($row['bs_credit'] < 0)({{ number_format(abs($row['bs_credit']), 2) }})@else{{ number_format($row['bs_credit'], 2) }}@endif
            </td>
        </tr>
    @endforeach
    <tr>
        <td colspan="7" style="padding: 0px !important;">
            <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
                <tr style="background: rgb(167, 167, 167); font-weight: bold;">
                    <td class="t l b" width="40%" align="center">Surplus/Devisit</td>
                    <td class="t l b" width="10%">&nbsp;</td>
                    <td class="t l b" width="10%">&nbsp;</td>
                    <td class="t l b" width="10%" align="right">
                        @if(($totals['surplus_deficit'] ?? 0) < 0)
                            ({{ number_format(abs($totals['surplus_deficit']), 2) }})
                        @else
                            {{ number_format($totals['surplus_deficit'] ?? 0, 2) }}
                        @endif
                    </td>
                    <td class="t l b" width="10%">&nbsp;</td>
                    <td class="t l b" width="10%">&nbsp;</td>
                    <td class="t l b r" width="10%" align="right">
                        @if(($totals['surplus_deficit'] ?? 0) < 0)
                            ({{ number_format(abs($totals['surplus_deficit']), 2) }})
                        @else
                            {{ number_format($totals['surplus_deficit'] ?? 0, 2) }}
                        @endif
                    </td>
                </tr>
                <tr style="background: rgb(242, 242, 242); font-weight: bold;">
                    <td class="t l b" align="center">Jumlah</td>
                    <td class="t l b" align="right">
                        @if($totals['ns_debit'] < 0)({{ number_format(abs($totals['ns_debit']), 2) }})@else{{ number_format($totals['ns_debit'], 2) }}@endif
                    </td>
                    <td class="t l b" align="right">
                        @if($totals['ns_credit'] < 0)({{ number_format(abs($totals['ns_credit']), 2) }})@else{{ number_format($totals['ns_credit'], 2) }}@endif
                    </td>
                    <td class="t l b" align="right">
                        @if($totals['lr_debit'] < 0)({{ number_format(abs($totals['lr_debit']), 2) }})@else{{ number_format($totals['lr_debit'], 2) }}@endif
                    </td>
                    <td class="t l b" align="right">
                        @if($totals['lr_credit'] < 0)({{ number_format(abs($totals['lr_credit']), 2) }})@else{{ number_format($totals['lr_credit'], 2) }}@endif
                    </td>
                    <td class="t l b" align="right">
                        @if($totals['bs_debit'] < 0)({{ number_format(abs($totals['bs_debit']), 2) }})@else{{ number_format($totals['bs_debit'], 2) }}@endif
                    </td>
                    <td class="t l b r" align="right">
                        @if($totals['bs_credit'] < 0)({{ number_format(abs($totals['bs_credit']), 2) }})@else{{ number_format($totals['bs_credit'], 2) }}@endif
                    </td>
                </tr>
            </table>

            <div style="margin-top: 16px;"></div>
            {!! $tanda_tangan ?? '' !!}
        </td>
    </tr>
</table>
@endsection
