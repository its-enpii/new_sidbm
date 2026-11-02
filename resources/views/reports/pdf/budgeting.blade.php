{{-- Paritas legacy pelaporan/view/e_budgeting.blade.php: Rencana vs Realisasi per akun --}}
@extends('reports.pdf.layout', ['title' => 'Laporan E-Budgeting', 'identity' => $identity, 'period' => $period])

@section('content')
<style>
    .eb-table tr th, .eb-table tr td { padding: 1px 3px !important; }
</style>

<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 10px;">
    <tr>
        <td colspan="3" align="center">
            <div style="font-size: 18px;"><b>{{ $title }}</b></div>
            <div style="font-size: 16px;"><b>{{ $sub_title }}</b></div>
        </td>
    </tr>
    <tr><td colspan="3" height="5"></td></tr>
</table>

<table class="eb-table" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 8px;">
    <thead>
        <tr style="background: rgb(232, 232, 232); font-weight: bold; font-size: 10px;">
            <th rowspan="2" class="t l b" width="20%">Rekening</th>
            @if (! $is_triwulan)
                <th rowspan="2" class="t l b" width="8%">{{ $previous_label }}</th>
            @endif
            @foreach ($month_labels as $label)
                <th colspan="2" class="t l b" width="18%" height="16">{{ $label }}</th>
            @endforeach
            <th colspan="2" class="t l b r" width="18%">{{ $total_label }}</th>
        </tr>
        <tr style="background: rgb(232, 232, 232); font-weight: bold; font-size: 10px;">
            @foreach ($month_labels as $label)
                <th class="t l b" width="9%">Rencana</th>
                <th class="t l b" width="9%">Realisasi</th>
            @endforeach
            <th class="t l b" width="9%">Rencana</th>
            <th class="t l b r" width="9%">Realisasi</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($groups as $l1)
            <tr style="background: rgb(200, 200, 200); font-weight: bold;">
                <td colspan="{{ $is_triwulan ? $colspan : $colspan + 1 }}" class="t l b r">
                    <b>{{ $l1['code'] }}. {{ $l1['name'] }}</b>
                </td>
            </tr>

            @foreach ($l1['children'] as $l2)
                <tr style="background: rgb(150, 150, 150); font-weight: bold;">
                    <td colspan="{{ $is_triwulan ? $colspan : $colspan + 1 }}" class="t l b r">
                        <b>{{ $l2['code'] }}. {{ $l2['name'] }}</b>
                    </td>
                </tr>

                @foreach ($l2['children'] as $l3)
                    @foreach ($l3['rows'] as $row)
                        <tr style="background: {{ $loop->iteration % 2 === 0 ? 'rgba(255, 255, 255)' : 'rgb(230, 230, 230)' }};">
                            <td class="t l b">{{ $row['code'] }}. {{ $row['name'] }}</td>
                            @if (! $is_triwulan)
                                <td class="t l b" align="right">{{ number_format($row['komulatif_bulan_lalu'], 2) }}</td>
                            @endif
                            @foreach ($row['display'] as $cell)
                                <td class="t l b" align="right">{{ number_format($cell['rencana'], 2) }}</td>
                                <td class="t l b" align="right">{{ number_format($cell['realisasi'], 2) }}</td>
                            @endforeach
                            <td class="t l b" align="right">{{ number_format($row['total_rencana'], 2) }}</td>
                            <td class="t l b r" align="right">{{ number_format($row['total_realisasi'], 2) }}</td>
                        </tr>
                    @endforeach
                @endforeach
            @endforeach

            <tr style="background: rgb(150, 150, 150); font-weight: bold;">
                <td align="center" class="t l b" height="14">Total Realisasi {{ $l1['name'] }}</td>
                @if (! $is_triwulan)
                    <td align="right" class="t l b">{{ number_format($l1['komulatif_bulan_lalu'], 2) }}</td>
                @endif
                @foreach ($l1['display'] as $cell)
                    <td align="right" class="t l b">{{ number_format($cell['rencana'], 2) }}</td>
                    <td align="right" class="t l b">{{ number_format($cell['realisasi'], 2) }}</td>
                @endforeach
                <td align="right" class="t l b">{{ number_format($l1['total_rencana'], 2) }}</td>
                <td align="right" class="t l b r">{{ number_format($l1['total_realisasi'], 2) }}</td>
            </tr>
        @endforeach

        <tr>
            <td colspan="{{ $is_triwulan ? $colspan : $colspan + 1 }}" style="padding: 0px !important;">
                <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 9px;">
                    <tr style="background: rgb(232, 232, 232); font-weight: bold; font-size: 8px;">
                        <th width="20%" class="t l b" height="18">Surplus</th>
                        @if (! $is_triwulan)
                            <th width="8%" class="t l b" align="right">{{ number_format($surplus['komulatif_lalu'], 2) }}</th>
                        @endif
                        @foreach ($surplus_months as $cell)
                            <th width="9%" class="t l b" align="right">{{ number_format($cell['rencana_surplus'], 2) }}</th>
                            <th width="9%" class="t l b" align="right">{{ number_format($cell['realisasi_surplus'], 2) }}</th>
                        @endforeach
                        <th width="9%" class="t l b" align="right">{{ number_format($surplus['komulatif_lalu'], 2) }}</th>
                        <th width="9%" class="t l b r" align="right">{{ number_format($surplus['komulatif_lalu_realisasi'], 2) }}</th>
                    </tr>
                </table>

                <div style="margin-top: 16px;"></div>
                {!! $tanda_tangan ?? '' !!}
            </td>
        </tr>
    </tbody>
</table>
@endsection
