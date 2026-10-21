@extends('reports.pdf.layout')

@section('content')
    <style>
        html { margin-left: 40px; margin-right: 40px; }
    </style>

    <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
        <tr>
            <td colspan="3" align="center">
                <div style="font-size: 18px;">
                    <b>DAFTAR TAGIHAN HARI INI</b>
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
            <tr style="background: rgb(230, 230, 230); font-weight: bold;">
                <th class="t l b" height="20" width="3%">No</th>
                <th class="t l b" width="20%">Kelompok - Loan ID.</th>
                <th class="t l b" width="14%">Ketua</th>
                <th class="t l b" width="25%">Alamat</th>
                <th class="t l b" width="8%">Tgl Cair</th>
                <th class="t l b" width="10%">Alokasi</th>
                <th class="t l b" width="10%">Tunggakan Pokok</th>
                <th class="t l b r" width="10%">Tunggakan Jasa</th>
            </tr>
        </thead>

        <tbody>
            @php $nomor = 1; @endphp
            @foreach ($loans as $loan)
                <tr>
                    <td class="t l b" align="center">{{ $nomor++ }}</td>
                    <td class="t l b">
                        {{ $loan['group_name'] }} - {{ $loan['loan_id'] }}
                    </td>
                    <td class="t l b">{{ $loan['ketua'] ?? '-' }}</td>
                    <td class="t l b">
                        {{ $loan['alamat'] ?? $loan['village_name'] }}
                    </td>
                    <td class="t l b" align="center">
                        {{ $loan['disbursed_at'] ? date('d/m/y', strtotime($loan['disbursed_at'])) : '' }}
                    </td>
                    <td class="t l b" align="right">{{ number_format($loan['alokasi'], 2) }}</td>
                    <td class="t l b" align="right">{{ number_format($loan['tunggakan_pokok'], 2) }}</td>
                    <td class="t l b r" align="right">{{ number_format($loan['tunggakan_jasa'], 2) }}</td>
                </tr>
            @endforeach

            <tr>
                <td colspan="8" style="padding: 0px !important;">
                    <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
                        <tr style="background: rgb(74, 74, 74); font-weight: bold; color: #fff;">
                            <td class="t l b r" height="15" width="70%" align="center">J U M L A H</td>
                            <td class="t l b r" width="10%" align="right">{{ number_format($totals['alokasi'], 2) }}</td>
                            <td class="t l b r" width="10%" align="right">{{ number_format($totals['tunggakan_pokok'], 2) }}</td>
                            <td class="t l b r" width="10%" align="right">{{ number_format($totals['tunggakan_jasa'], 2) }}</td>
                        </tr>
                    </table>

                    <div style="margin-top: 16px;"></div>
                    {!! $tanda_tangan ?? '' !!}
                </td>
            </tr>
        </tbody>
    </table>
@endsection
